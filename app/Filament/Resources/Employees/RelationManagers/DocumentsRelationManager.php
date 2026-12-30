<?php

namespace App\Filament\Resources\Employees\RelationManagers;

use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Configuration\Services\OptionLists;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\DocumentRetention;
use App\Domain\Documents\Services\Documents;
use App\Domain\Documents\Services\EmployeeDocumentDownloads;
use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\Services\ProfileSectionVisibility;
use App\Filament\Support\AuditReasonField;
use App\Filament\Support\DocumentUploadHint;
use App\Support\Numbering\NumberSeries;
use App\Support\Storage\StagedUpload;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;
use Livewire\Component;
use RuntimeException;

/** Document collection (§39): private storage, verification, signed downloads. */
class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    /** Browser event: a document was added, verified, rejected or deleted (Check details counts them again). */
    public const CHANGED = 'employee-documents-changed';

    /** Browser event: show this document beside the details (Check details). */
    public const SHOW = 'employee-document-show';

    /** On Check details "View" shows the document beside the details; anywhere else it opens over the page. */
    public bool $beside = false;

    #[On(self::CHANGED)]
    public function documentsChanged(): void
    {
        // The list is read again as it renders: a document may be verified or rejected beside it.
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        // HROne setup parity CA-6: the profile-section matrix (section documents) can only hide the tab.
        return (auth()->user()?->can('document.view') ?? false)
            && app(ProfileSectionVisibility::class)->allows(auth()->user(), $ownerRecord, 'documents');
    }

    /**
     * Owner, 2026-11-27: one place for each list. The documents are listed once, under Documents on the Employee 360, so
     * deleting one is there too (still only for document.delete, through Documents::delete); upload, verify and reject were
     * always there.
     */
    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['type', 'uploader', 'verifier']))
            ->columns([
                TextColumn::make('title')->weight('medium')->description(fn (EmployeeDocument $record) => $record->original_name)->searchable(),
                TextColumn::make('type.name')->label('Type')->placeholder('—'),
                TextColumn::make('type.category')->label('Category')->badge()->color('gray')->formatStateUsing(fn (?string $state) => app(OptionLists::class)->label('document_categories', $state))->placeholder('—'),
                TextColumn::make('version')->formatStateUsing(fn ($state) => "v{$state}"),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    'verified' => 'success', 'rejected' => 'danger', 'archived' => 'gray', default => 'warning',
                })->formatStateUsing(fn (string $state) => EmployeeDocument::STATUSES[$state] ?? $state),
                TextColumn::make('expires_on')->date()->placeholder('—')->color(fn (EmployeeDocument $record) => $record->isExpired() ? 'danger' : null),
                // Documents governance: a legal hold, and a file retention deleted (the record stays).
                TextColumn::make('governance')->label('Retention')->badge()->placeholder('—')
                    ->state(fn (EmployeeDocument $record) => $record->isOnLegalHold() ? 'Legal hold' : ($record->isFileDeleted() ? 'File deleted' : null))
                    ->color(fn (?string $state) => $state === 'Legal hold' ? 'warning' : 'gray')
                    ->tooltip(fn (EmployeeDocument $record) => $record->isOnLegalHold() ? $record->legal_hold_reason : ($record->isFileDeleted() ? 'Deleted '.$record->file_deleted_at?->format('j M Y') : null)),
                // HROne parity MS-3 (22.2.9 #5): the uploader's comment (My HR, or a document attached to a profile change).
                TextColumn::make('upload_comment')->label('Uploader comment')->limit(60)->placeholder('—')->toggleable(),
                TextColumn::make('uploader.name')->label('Uploaded by')->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->label('Uploaded')->dateTime()->sortable()->toggleable(),
            ])
            ->filters([SelectFilter::make('status')->options(EmployeeDocument::STATUSES)])
            ->defaultSort('id', 'desc')
            ->headerActions([
                self::downloadAll(fn () => $this->getOwnerRecord())->label('Download all')->hidden(fn () => $this->beside),
                Action::make('upload')
                    ->label('Upload')
                    ->icon('heroicon-m-arrow-up-tray')
                    ->authorize(fn () => auth()->user()->can('document.upload'))
                    ->schema([
                        // Grouped by category (Identity, Education, …): 10th marksheet to doctorate, every government ID.
                        Select::make('document_type_id')->label('Document type')->options(fn () => DocumentType::grouped(DocumentType::query()->where('status', 'active')
                            // Configuration applicability: the document types the employee's company uses.
                            ->when(NumberSeries::companyOf($this->getOwnerRecord()), fn ($q, $company) => app(EntityApplicability::class)->constrain($q, $company))
                            ->orderBy('name')->get()))->searchable()->live(),
                        DocumentUploadHint::make(),
                        TextInput::make('title')->maxLength(255),
                        FileUpload::make('file')->required()->disk(StagedUpload::disk())->directory('tmp-uploads')->maxSize(config('humiq.documents.max_kb'))
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])
                            // The file keeps the name it had on the uploader's computer (not the staging name).
                            ->storeFileNamesIn('file_name'),
                        Hidden::make('file_name'),
                        DatePicker::make('issued_on')->native(false),
                        DatePicker::make('expires_on')->native(false)->required(fn (Get $get) => (bool) DocumentType::query()->find($get('document_type_id'))?->requires_expiry),
                        AuditReasonField::make(),
                    ])
                    ->action(function (array $data) {
                        // Production readiness closure: works whatever the staging disk (no local ->path()).
                        $file = StagedUpload::toUploadedFile($data['file'], is_string($data['file_name'] ?? null) ? $data['file_name'] : null);
                        $type = isset($data['document_type_id']) ? DocumentType::query()->find($data['document_type_id']) : null;

                        try {
                            app(Documents::class)->store($this->getOwnerRecord(), $file, $type, $data['title'] ?? null, $data['expires_on'] ?? null, $data['issued_on'] ?? null, $data[AuditReasonField::NAME] ?? null);
                        } finally {
                            StagedUpload::discard($data['file'], $file);
                        }

                        Notification::make()->success()->title('Document uploaded')->send();
                        $this->dispatch(self::CHANGED);
                    }),
            ])
            ->recordActions([
                Action::make('viewDocument')->label('View')->icon('heroicon-m-eye')
                    ->visible(fn (EmployeeDocument $record) => ! $record->isFileDeleted())
                    ->modalHidden(fn (?EmployeeDocument $record) => $this->showsBeside($record))
                    ->modalHeading(fn (EmployeeDocument $record) => $record->title)
                    ->modalDescription(fn (EmployeeDocument $record) => EmployeeDocument::STATUSES[$record->status] ?? $record->status)
                    ->modalWidth(Width::SevenExtraLarge)->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->modalContent(fn (EmployeeDocument $record) => view('filament.employees.document-file', ['document' => $record, 'height' => '72vh']))
                    ->action(fn (EmployeeDocument $record) => $this->showsBeside($record) ? $this->dispatch(self::SHOW, id: $record->id) : null),
                Action::make('download')->label('Download')->icon('heroicon-m-arrow-down-tray')->color('gray')
                    ->visible(fn (EmployeeDocument $record) => ! $record->isFileDeleted())
                    ->url(fn (EmployeeDocument $record) => app(Documents::class)->downloadUrl($record))
                    ->openUrlInNewTab(),
                self::verifyDocument(),
                self::rejectDocument(),
                // Documents governance: a legal hold stops retention and deletion until it is released (with a reason).
                Action::make('legalHold')->label('Legal hold')->icon('heroicon-m-lock-closed')->color('warning')
                    ->visible(fn (EmployeeDocument $record) => ! $record->isOnLegalHold() && auth()->user()->can('legalHold', $record))
                    ->schema([Textarea::make('reason')->label('Reason')->required()->minLength(3)->maxLength(500)])
                    ->action(fn (EmployeeDocument $record, array $data) => self::governance(fn () => app(DocumentRetention::class)->hold($record, $data['reason']), 'Legal hold placed')),
                Action::make('releaseHold')->label('Release hold')->icon('heroicon-m-lock-open')->color('gray')
                    ->visible(fn (EmployeeDocument $record) => $record->isOnLegalHold() && auth()->user()->can('legalHold', $record))
                    ->schema([Textarea::make('reason')->label('Reason')->required()->minLength(3)->maxLength(500)])
                    ->action(fn (EmployeeDocument $record, array $data) => self::governance(fn () => app(DocumentRetention::class)->release($record, $data['reason']), 'Legal hold released')),
                DeleteAction::make()->using(fn (EmployeeDocument $record) => app(Documents::class)->delete($record, 'Deleted from Employee 360'))->after(fn () => $this->dispatch(self::CHANGED)),
            ]);
    }

    /**
     * Phase 12 separation of duties: whoever uploaded a document does not verify or reject it. The actions stay in place for
     * them, switched off with the reason, instead of failing after the click. Also used beside the document on Check details.
     */
    public static function verifyDocument(): Action
    {
        return self::reviewAction('verify', true)->label('Verify')->icon('heroicon-m-check-badge')->color('success')
            ->schema([Textarea::make('note')->maxLength(255)]);
    }

    public static function rejectDocument(): Action
    {
        return self::reviewAction('reject', false)->label('Reject')->icon('heroicon-m-x-mark')->color('danger')
            ->schema([Textarea::make('note')->required()->maxLength(255)]);
    }

    private static function reviewAction(string $name, bool $verified): Action
    {
        return Action::make($name)
            ->visible(fn (?EmployeeDocument $record) => $record?->status === 'pending' && auth()->user()->can('verify', $record))
            ->disabled(fn (?EmployeeDocument $record) => $record !== null && self::uploadedByMe($record))
            ->tooltip(fn (?EmployeeDocument $record) => $record !== null && self::uploadedByMe($record) ? self::OWN_UPLOAD : null)
            ->action(fn (EmployeeDocument $record, array $data) => self::review($record, $verified, $data['note'] ?? null))
            ->after(fn (Component $livewire) => $livewire->dispatch(self::CHANGED));
    }

    /**
     * Owner, 2026-12-30: every current document in one zip, at once, to compare with the profile one by one. The link is made
     * on the click, so it works however long the page has been open.
     *
     * @param  Closure(): Employee  $employee
     */
    public static function downloadAll(Closure $employee): Action
    {
        return Action::make('downloadAll')->label('Download all documents')->icon('heroicon-m-arrow-down-tray')->color('gray')
            ->visible(fn () => EmployeeDocumentDownloads::mayDownload(auth()->user()) && EmployeeDocumentDownloads::current($employee())->whereNull('file_deleted_at')->exists())
            ->action(function (Component $livewire) use ($employee) {
                if (($refusal = app(EmployeeDocumentDownloads::class)->refusal($employee())) !== null) {
                    Notification::make()->danger()->title($refusal)->send();

                    return;
                }
                $livewire->redirect(EmployeeDocumentDownloads::allUrl($employee()));
            });
    }

    /** A refusal (no right, already held) is a notice, never the server-error page. */
    private static function governance(callable $work, string $done): void
    {
        try {
            $work();
            Notification::make()->success()->title($done)->send();
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    /** An earlier version is not one of the documents to compare: it opens over the page, as everywhere else. */
    private function showsBeside(?EmployeeDocument $record): bool
    {
        return $this->beside && $record !== null && $record->status !== 'archived';
    }

    private const OWN_UPLOAD = 'You uploaded this document, so someone else verifies it.';

    private static function uploadedByMe(EmployeeDocument $record): bool
    {
        return $record->uploaded_by !== null && (int) $record->uploaded_by === (int) auth()->id();
    }

    /** Verify or reject; a refusal (the uploader, a document already decided) is a notice, never the server-error page. */
    private static function review(EmployeeDocument $record, bool $verified, ?string $note): void
    {
        try {
            app(Documents::class)->review($record, $verified, $note);
            Notification::make()->success()->title($verified ? 'Document verified' : 'Document rejected')->send();
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }
}
