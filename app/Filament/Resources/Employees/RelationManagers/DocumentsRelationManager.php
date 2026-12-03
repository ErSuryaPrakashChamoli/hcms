<?php

namespace App\Filament\Resources\Employees\RelationManagers;

use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Configuration\Services\OptionLists;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\Documents;
use App\Domain\Experience\Services\ProfileSectionVisibility;
use App\Filament\Support\AuditReasonField;
use App\Filament\Support\DocumentUploadHint;
use App\Support\Numbering\NumberSeries;
use App\Support\Storage\StagedUpload;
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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Document collection (§39): private storage, verification, signed downloads. */
class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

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
                // HROne parity MS-3 (22.2.9 #5): the uploader's comment (My HR, or a document attached to a profile change).
                TextColumn::make('upload_comment')->label('Uploader comment')->limit(60)->placeholder('—')->toggleable(),
                TextColumn::make('uploader.name')->label('Uploaded by')->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->label('Uploaded')->dateTime()->sortable()->toggleable(),
            ])
            ->filters([SelectFilter::make('status')->options(EmployeeDocument::STATUSES)])
            ->defaultSort('id', 'desc')
            ->headerActions([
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
                        TextInput::make('title')->maxLength(255)->helperText('Defaults to the document type name.'),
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
                    }),
            ])
            ->recordActions([
                Action::make('download')->label('Download')->icon('heroicon-m-arrow-down-tray')->color('gray')
                    ->url(fn (EmployeeDocument $record) => app(Documents::class)->downloadUrl($record))
                    ->openUrlInNewTab(),
                // Phase 12 separation of duties: whoever uploaded a document does not verify or reject it. The actions stay
                // in place for them, switched off with the reason, instead of failing after the click.
                Action::make('verify')->label('Verify')->icon('heroicon-m-check-badge')->color('success')
                    ->visible(fn (EmployeeDocument $record) => $record->status === 'pending' && auth()->user()->can('verify', $record))
                    ->disabled(fn (EmployeeDocument $record) => self::uploadedByMe($record))
                    ->tooltip(fn (EmployeeDocument $record) => self::uploadedByMe($record) ? self::OWN_UPLOAD : null)
                    ->schema([Textarea::make('note')->maxLength(255)])
                    ->action(fn (EmployeeDocument $record, array $data) => self::review($record, true, $data['note'] ?? null)),
                Action::make('reject')->label('Reject')->icon('heroicon-m-x-mark')->color('danger')
                    ->visible(fn (EmployeeDocument $record) => $record->status === 'pending' && auth()->user()->can('verify', $record))
                    ->disabled(fn (EmployeeDocument $record) => self::uploadedByMe($record))
                    ->tooltip(fn (EmployeeDocument $record) => self::uploadedByMe($record) ? self::OWN_UPLOAD : null)
                    ->schema([Textarea::make('note')->required()->maxLength(255)])
                    ->action(fn (EmployeeDocument $record, array $data) => self::review($record, false, $data['note'])),
                DeleteAction::make()->using(fn (EmployeeDocument $record) => app(Documents::class)->delete($record, 'Deleted from Employee 360')),
            ]);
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
