<?php

namespace App\Filament\Pages;

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImportRow;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\ImportGovernance;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Employment\Imports\Workbooks\CheckProgress;
use App\Domain\Employment\Imports\Workbooks\DependencyPlanner;
use App\Domain\Employment\Imports\Workbooks\WorkbookCatalogue;
use App\Domain\Employment\Imports\Workbooks\WorkbookImports;
use App\Domain\Employment\Imports\Workbooks\WorkbookWriter;
use App\Filament\Support\ImportActions;
use App\Support\Storage\ScratchSpace;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Master uploads (Admin → Data import → Preferred imports): one Excel workbook for many kinds of data. Choose the
 * workbook → download its template and upload it (with what it is for: add, update or both) → the workbook is read and
 * every row checked in the background → match the names it uses that are not in HumIQ (departments, units, divisions,
 * companies …), once each and in bulk, after which the rows are checked again in one go → review what each worksheet
 * will add, update or skip, and the problems left, most common first (error workbook) → approve and import (queued) →
 * follow each worksheet's progress and results. Worksheets are ordinary uploads of their own type underneath, so every
 * rule, permission and audit record of the single uploads applies.
 */
class MasterImport extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    public const STEPS = ['Choose', 'Upload', 'Match names', 'Check rows', 'Import'];

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'data-import/master-uploads';

    protected static ?string $title = 'Master uploads';

    protected string $view = 'filament.pages.master-import';

    /** The chosen workbook (WorkbookCatalogue key). */
    #[Url]
    public ?string $workbook = null;

    /** The master upload being followed. */
    #[Url]
    public ?int $upload = null;

    /** @var array<string, mixed> */
    public array $data = [];

    /** The worksheet whose rows to look at are open in the review (waiting, blocked, with errors, failed). */
    public ?string $rowsSheet = null;

    /** Bumped after a name is decided, so the review panel remounts with the fresh report. */
    public int $referencesRevision = 0;

    /** The rows step: the names in the workbook are open for a glance (matched, settled, left). */
    public bool $namesOpen = false;

    public static function canAccess(): bool
    {
        return WorkbookCatalogue::visible(auth()->user()) !== [];
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if ($this->upload !== null) {
            $this->workbook = WorkbookImports::key($this->current());
        } elseif ($this->workbook !== null && ! WorkbookCatalogue::allowed(auth()->user(), $this->workbook)) {
            $this->workbook = null;
        }
        $this->form->fill(['mode' => 'both']);
    }

    public function getTitle(): string
    {
        return WorkbookCatalogue::find($this->workbook)['label'] ?? 'Master uploads';
    }

    public function form(Schema $schema): Schema
    {
        $uploading = fn () => $this->workbook !== null && $this->upload === null;

        return $schema->statePath('data')->components([
            Radio::make('mode')->label('What is this workbook for?')->required()->extraAttributes(['class' => 'pos-di-choices'])
                ->options(array_map(fn (array $m) => $m[0], WorkbookImports::MODES))->descriptions(array_map(fn (array $m) => $m[1], WorkbookImports::MODES))
                ->visible($uploading),
            FileUpload::make('file')->label('Your workbook')->hiddenLabel()->disk(EmployeeImports::disk())->directory(fn () => EmployeeImports::directory())->visibility('private')
                ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/octet-stream', 'application/zip'])
                ->maxSize((int) config('humiq.documents.max_kb', 10240))->storeFileNamesIn('original_name')->required()
                ->placeholder(fn () => '<span class="pos-di-drop-icon">'.svg('heroicon-o-arrow-up-tray')->toHtml().'</span><span class="pos-di-drop-main">Drop your Excel workbook here</span>'
                    .'<span class="pos-di-drop-hint">or <span class="filepond--label-action">browse your computer</span> · .xlsx</span>')
                ->extraAttributes(['class' => 'pos-di-dropzone'])->visible($uploading),
            Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(2)
                ->visible(fn () => $this->canApprove()),
        ]);
    }

    // ---- what the view shows --------------------------------------------------------------------------------------

    /** The step the stepper shows (0-based). */
    public function step(): int
    {
        if ($this->workbook === null) {
            return 0;
        }
        if ($this->upload === null) {
            return 1;
        }
        $import = $this->current();
        if (in_array($import->status, ['approved', 'importing', 'imported'], true) || ($import->status === 'failed' && $import->imported_at !== null)) {
            return 4;
        }
        if (WorkbookImports::checking($import)) {
            // The first check reads the workbook and finds its names; a check after names were matched checks the rows.
            return ($import->options['check']['reread'] ?? true) === false ? 3 : 2;
        }

        return $import->status === 'validated' && ! WorkbookImports::names($import)['first'] ? 3 : 2;
    }

    /** @return list<array<string, mixed>> the workbooks this person may use, with their worksheets */
    public function workbooks(): array
    {
        return array_map(fn (string $key) => self::card($key), WorkbookCatalogue::visible(auth()->user()));
    }

    /** @return array<string, mixed> a workbook with its worksheets in run order */
    public function describe(string $key): array
    {
        return self::card($key);
    }

    /** @return array<string, mixed> a workbook for the signed-in person: its worksheets they may upload, in run order */
    public static function card(string $key): array
    {
        $sheets = WorkbookCatalogue::sheetsFor(auth()->user(), $key);
        $plan = DependencyPlanner::plan($sheets);

        return array_merge(WorkbookCatalogue::get($key), [
            'tone' => DataImport::TONES[WorkbookCatalogue::WORKBOOKS[$key]['head']] ?? 'iris',
            'sheets' => array_map(fn (string $title) => ['title' => $title, 'about' => $sheets[$title]['process']['about'], 'after' => $plan['after'][$title], 'stage' => $plan['stages'][$title]], $plan['order']),
            'all' => count(WorkbookCatalogue::WORKBOOKS[$key]['sheets']),
            'url' => static::getUrl(['workbook' => $key]),
        ]);
    }

    public function tone(): string
    {
        $tone = DataImport::TONES[WorkbookCatalogue::WORKBOOKS[$this->workbook]['head'] ?? ''] ?? 'iris';

        return "--pos-tone: var(--pos-hue-{$tone}); --pos-tone-bg: var(--pos-hue-{$tone}-bg);";
    }

    /** The master upload being followed (only one this person may see). */
    public function current(): EmployeeImport
    {
        $import = EmployeeImport::query()->find($this->upload);
        abort_if($import === null || ! $import->isWorkbook(), 404);
        abort_unless(auth()->user()?->can('view', $import), 403);

        return $import;
    }

    /** @return array<string, mixed> everything the check / import steps show */
    public function review(): array
    {
        $import = $this->current();
        $sheets = WorkbookImports::sheetSummaries($import);
        $user = auth()->user();

        return [
            'import' => $import,
            'checking' => WorkbookImports::checking($import),
            // Where the background check stands: stage, times, time left, and whether it is stuck (CheckProgress).
            'live' => WorkbookImports::checking($import) ? CheckProgress::view($import) : null,
            'sheets' => array_map(fn (array $s) => $s + ['url' => $s['child_model'] !== null ? RecentUploads::urlFor($s['child_model']) : null], $sheets),
            'blocked' => WorkbookImports::blockedSheets($import),
            'warnings' => (array) ($import->options['warnings'] ?? []),
            'waiting' => (int) ($import->options['waiting'] ?? 0),
            'review_rows' => array_sum(array_column($sheets, 'review')),
            'approval' => ImportGovernance::approvalLabel($import),
            'waiting_for' => ImportGovernance::waitingFor($import, $user),
            'can_approve' => $this->canApprove(),
            'can_send' => $this->canSend(),
            'can_start' => $import->status === 'approved' && in_array((int) $user?->getKey(), [(int) $import->uploaded_by, (int) $import->approved_by], true),
            'progress' => $this->progress($import, $sheets),
            'active' => WorkbookImports::checking($import) || $import->status === 'importing',
            'references' => $import->status === 'validated' && ! WorkbookImports::checking($import) ? ($import->options['references'] ?? null) : null,
            // Names first: the names to decide, and whether the review shows them before the rows.
            'names' => WorkbookImports::names($import),
            // The problems left, most common first (kept when the workbook was checked).
            'error_kinds' => (array) ($import->options['error_kinds'] ?? []),
            'outcomes' => array_count_values(array_map(fn (array $s) => $s['outcome'], $sheets)),
        ];
    }

    /**
     * The rows to look at in one worksheet: waiting for an earlier worksheet, blocked by one, with errors, or failed
     * when run — with their worksheet row, what is wrong and what they depend on. The first 50; the error workbook has all.
     *
     * @return list<array{row: string, status: string, problem: string, depends: string}>
     */
    public function sheetRows(): array
    {
        if ($this->rowsSheet === null || $this->upload === null) {
            return [];
        }
        $child = EmployeeImport::query()->where('parent_id', $this->current()->getKey())->where('sheet', $this->rowsSheet)->where('status', '!=', 'discarded')->first();
        if ($child === null) {
            return [];
        }

        return $child->rows()->where(fn ($q) => $q->whereIn('action', ['error', 'waiting'])->orWhere('status', 'failed'))
            ->orderBy('row_number')->limit(50)->get()
            ->map(fn (EmployeeImportRow $row) => [
                'row' => (string) ($row->data[WorkbookImports::ROW_COLUMN] ?? $row->row_number + 1),
                'status' => WorkbookImports::rowStatus($row),
                'problem' => WorkbookImports::rowProblem($row),
                'depends' => collect((array) ($row->match['depends_on'] ?? []))->map(fn (array $h) => ($h['label'] ?? '')." {$h['key']} · {$h['sheet']} row {$h['row']}".(($h['state'] ?? '') === 'blocked' ? ' (has errors)' : ''))->implode('; '),
            ])->all();
    }

    public function showRows(string $sheet): void
    {
        $this->rowsSheet = $this->rowsSheet === $sheet ? null : $sheet;
    }

    /**
     * Name review (ReferenceReview): the person applied their choices (or added what was missing on its own screen and
     * asked to check again). The rows are checked again ONCE, without reading the workbook again. Names left undecided,
     * refused or found only now are asked next; with none left, the review moves on to the rows. Only this upload, and
     * only while it is checked and not yet approved.
     */
    #[On('references-resolved')]
    public function referencesResolved(string $scope, string $key = '', bool $applied = false): void
    {
        if ($this->upload === null || $scope !== 'employee_imports:'.$this->upload) {
            return;
        }
        $import = $this->current();
        if ($import->status !== 'validated' || WorkbookImports::checking($import)) {
            return;
        }
        try {
            app(WorkbookImports::class)->queueCheck($import->refresh(), reread: false);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('The workbook could not be checked again')->body($e->getMessage())->send();
        }
        $this->referencesRevision++;
    }

    /** Names first: the person moved on to the rows without deciding the rest (their rows keep the errors). */
    #[On('references-skipped')]
    public function referencesSkipped(string $scope): void
    {
        if ($this->upload !== null && $scope === 'employee_imports:'.$this->upload) {
            WorkbookImports::skipNames($this->current(), true);
            $this->namesOpen = false;
        }
    }

    /** The rows step: back to matching the names left undecided. */
    public function matchNames(): void
    {
        $import = $this->current();
        if ($import->status === 'validated' && ! WorkbookImports::checking($import)) {
            WorkbookImports::skipNames($import, false);
            $this->referencesRevision++;
        }
    }

    /** The rows step: show or hide the names in the workbook (for a glance). */
    public function toggleNames(): void
    {
        $this->namesOpen = ! $this->namesOpen;
    }

    /** Whether this person may approve the checked workbook now. */
    public function canApprove(): bool
    {
        return $this->ready() && ImportGovernance::mayApproveNow($this->current(), auth()->user());
    }

    /** Whether this person may send the checked workbook to its approval workflow now (none is deciding it). */
    public function canSend(): bool
    {
        return $this->ready() && ImportGovernance::maySendForApproval($this->current(), auth()->user());
    }

    public function sendForApproval(): void
    {
        if ($this->canSend()) {
            ImportActions::run(fn () => ImportGovernance::sendForApproval($this->current(), auth()->user()), 'Sent for approval');
        }
    }

    /** Whether the workbook is checked and ready to approve: names decided, nothing blocked or to review, rows to go. */
    private function ready(): bool
    {
        if ($this->upload === null) {
            return false;
        }
        $import = $this->current();

        return ! ($import->status !== 'validated' || WorkbookImports::checking($import) || WorkbookImports::names($import)['first'] || WorkbookImports::blockedSheets($import) !== []
            || (int) $import->review_count > 0 || (int) $import->create_count + (int) $import->update_count + (int) ($import->options['waiting'] ?? 0) === 0);
    }

    /** @return list<EmployeeImport> this person's earlier master uploads (of the chosen workbook, or all) */
    public function previous(): array
    {
        $user = auth()->user();
        $types = $this->workbook !== null ? [WorkbookCatalogue::type($this->workbook)] : array_map(fn (string $k) => WorkbookCatalogue::type($k), WorkbookCatalogue::visible($user));

        return EmployeeImport::query()->with('uploader')->whereIn('type', $types)->whereNull('parent_id')->where('status', '!=', 'discarded')
            ->when($this->upload !== null, fn ($q) => $q->whereKeyNot($this->upload))
            ->latest('id')->limit(50)->get()->filter(fn (EmployeeImport $i) => $user !== null && WorkbookImports::maySee($user, $i))->take(8)->values()->all();
    }

    /** @return list<EmployeeImport> this person's uploads of the chosen workbook still being checked (shown on the upload step) */
    public function inProgress(): array
    {
        $user = auth()->user();

        return $this->workbook === null || $user === null ? [] : WorkbookImports::inProgress($user, $this->workbook)->all();
    }

    public function urlFor(EmployeeImport $import): string
    {
        return static::getUrl(['upload' => $import->getKey()]);
    }

    public static function statusLabel(EmployeeImport $import): string
    {
        return match (true) {
            WorkbookImports::checking($import) => 'Checking · '.CheckProgress::line($import),
            $import->status === 'validated' => 'Checked',
            $import->status === 'approved' => 'Approved',
            $import->status === 'importing' => 'Importing',
            $import->status === 'imported' => (int) $import->failure_count > 0 ? 'Imported with failures' : 'Imported',
            $import->status === 'failed' => 'Failed',
            default => ucfirst((string) $import->status),
        };
    }

    // ---- actions ---------------------------------------------------------------------------------------------------

    public function choose(string $key): void
    {
        $this->redirect(static::getUrl(['workbook' => $key]), navigate: true);
    }

    public function downloadTemplate(): StreamedResponse
    {
        return $this->templateDownload(false);
    }

    public function downloadSample(): StreamedResponse
    {
        return $this->templateDownload(true);
    }

    /** Upload the workbook; it is read and checked in the background. */
    public function uploadAndCheck(): void
    {
        abort_unless($this->workbook !== null && WorkbookCatalogue::allowed(auth()->user(), $this->workbook), 403);
        $state = $this->form->getState();
        $name = $state['original_name'] ?? null;
        $name = (string) (is_array($name) ? (reset($name) ?: basename((string) $state['file'])) : ($name ?? basename((string) $state['file'])));
        $path = (string) $state['file'];
        $disk = Storage::disk(EmployeeImports::disk());
        $checksum = rescue(fn () => $disk->checksum($path), null, false);
        $size = (int) rescue(fn () => $disk->size($path), 0, false);
        // The same file while its first copy is still being checked: follow that one rather than checking it twice.
        // Compared by content (checksum) when both have one; by name and size only when one does not (a file of the same
        // name and size but other content is a new workbook).
        $same = WorkbookImports::inProgress(auth()->user(), $this->workbook)->first(fn (EmployeeImport $i) => $checksum !== null && isset($i->options['checksum'])
            ? $i->options['checksum'] === $checksum
            : $i->original_name === $name && (int) $i->size_bytes === $size);
        if ($same !== null) {
            rescue(fn () => $disk->delete($path), null, false);
            Notification::make()->warning()->title('This workbook is already being checked')->persistent()
                ->body('You uploaded the same file at '.$same->created_at?->copy()->setTimezone(CheckProgress::zone())->format('H:i').'.')->send();
            $this->redirect(static::getUrl(['upload' => $same->getKey()]), navigate: true);

            return;
        }
        try {
            $import = ImportTypes::register(WorkbookCatalogue::type($this->workbook), $path, $name, auth()->user(), array_filter(['mode' => (string) ($state['mode'] ?? 'both'), 'checksum' => $checksum]));
            app(WorkbookImports::class)->queueCheck($import);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('The workbook could not be taken')->body($e->getMessage())->persistent()->send();

            return;
        }
        $this->redirect(static::getUrl(['upload' => $import->getKey()]), navigate: true);
    }

    /** Approve the checked workbook and, when this person may, start the import at once. */
    public function approve(): void
    {
        $import = $this->current();
        if (! $this->canApprove()) {
            return;
        }
        $reason = (string) ($this->form->getState()['reason'] ?? '');
        $service = app(WorkbookImports::class);
        try {
            $service->approve($import, auth()->user(), $reason);
            $service->start($import->refresh(), auth()->user());
            Notification::make()->success()->title('Import started')->body('Each worksheet runs in order; this page shows its progress.')->send();
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Not allowed')->body($e->getMessage())->persistent()->send();
        }
    }

    /** Start an approved workbook (approved by a checker or a workflow). */
    public function startImport(): void
    {
        try {
            app(WorkbookImports::class)->start($this->current(), auth()->user());
            Notification::make()->success()->title('Import started')->send();
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Not allowed')->body($e->getMessage())->persistent()->send();
        }
    }

    /** Drop this upload and upload a corrected workbook. */
    public function uploadAgain(): void
    {
        $import = $this->current();
        if (! in_array($import->status, ['importing', 'imported', 'discarded'], true) && ! ($import->status === 'failed' && $import->imported_at !== null)) {
            try {
                app(WorkbookImports::class)->discard($import, 'Replaced by a corrected workbook');
            } catch (RuntimeException) {
                // Already past discarding: the corrected workbook is a new upload either way.
            }
        }
        $this->redirect(static::getUrl(['workbook' => $this->workbook]), navigate: true);
    }

    public function downloadErrors(): ?StreamedResponse
    {
        $import = $this->current();
        $path = ScratchSpace::path('workbook-tmp/errors-'.Str::ulid().'.xlsx');
        @mkdir(dirname($path), 0700, true);
        if (app(WorkbookWriter::class)->errors($import, $path) === null) {
            Notification::make()->success()->title('No rows with problems')->body('Every row was checked or imported without errors.')->send();

            return null;
        }

        return self::streamFile($path, Str::slug(pathinfo((string) $import->original_name, PATHINFO_FILENAME)).'-errors.xlsx');
    }

    /** wire:poll while the workbook is checked or imported, and the Refresh button: the page reads the upload again. */
    public function refreshStatus(): void {}

    /** No background worker took the check (or it stopped part-way): check the workbook here, in this request. */
    public function checkHere(): void
    {
        $this->restartCheck(true);
    }

    /** The check stopped part-way, or waits too long: queue it again for the background worker. */
    public function checkAgain(): void
    {
        $this->restartCheck(false);
    }

    private function restartCheck(bool $here): void
    {
        $import = $this->current();
        abort_unless((int) $import->uploaded_by === (int) auth()->id(), 403);
        if (! WorkbookImports::checking($import)) {
            return;
        }
        try {
            $import = app(WorkbookImports::class)->restartCheck($import, $here);
        } catch (RuntimeException $e) {
            Notification::make()->warning()->title('Not started again')->body($e->getMessage())->send();

            return;
        }
        match (true) {
            ! $here => Notification::make()->info()->title('Queued again')->body('It starts again from the beginning.')->send(),
            $import->status === 'failed' => Notification::make()->danger()->title('The workbook could not be checked')->body((string) $import->error)->send(),
            WorkbookImports::checking($import) => Notification::make()->warning()->title('The check is running elsewhere')->body('This page follows the other check.')->send(),
            default => Notification::make()->success()->title('Checked')->body('Every row was checked. Review the result below.')->send(),
        };
    }

    // ---- internals -------------------------------------------------------------------------------------------------

    /** @param list<array<string, mixed>> $sheets @return array{done: int, total: int, percent: int, sheet: ?string} */
    private function progress(EmployeeImport $import, array $sheets): array
    {
        $total = max(1, array_sum(array_map(fn (array $s) => (int) $s['rows'], $sheets)));
        $done = array_sum(array_map(fn (array $s) => in_array($s['child_status'], ['imported', 'failed'], true) ? (int) $s['rows'] : (int) $s['done'], $sheets));

        return ['done' => $done, 'total' => $total, 'percent' => (int) floor(100 * min($done, $total) / $total), 'sheet' => $import->options['progress']['sheet'] ?? null];
    }

    /** A workbook card's Template button (master-upload-cards). */
    public function downloadWorkbookTemplate(string $key): StreamedResponse
    {
        return self::templateResponse($key, false);
    }

    /**
     * The template (or sample) of a workbook for the signed-in person, as a download: only the worksheets they may
     * upload, with their own codes in the example rows. Shared with Data import's Preferred imports band.
     */
    public static function templateResponse(string $key, bool $sample): StreamedResponse
    {
        abort_unless(WorkbookCatalogue::allowed(auth()->user(), $key), 403);
        $path = ScratchSpace::path('workbook-tmp/template-'.Str::ulid().'.xlsx');
        @mkdir(dirname($path), 0700, true);
        app(WorkbookWriter::class)->template($key, auth()->user(), $sample, $path);

        return self::streamFile($path, Str::slug(WorkbookCatalogue::get($key)['label']).($sample ? '-sample' : '-template').'.xlsx');
    }

    private function templateDownload(bool $sample): StreamedResponse
    {
        abort_unless($this->workbook !== null, 404);

        return self::templateResponse($this->workbook, $sample);
    }

    private static function streamFile(string $path, string $name): StreamedResponse
    {
        return response()->streamDownload(function () use ($path) {
            readfile($path);
            @unlink($path);
        }, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
