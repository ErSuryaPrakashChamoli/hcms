<?php

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Employment\Imports\Workbooks\CheckProgress;
use App\Domain\Employment\Imports\Workbooks\WorkbookCatalogue;
use App\Domain\Employment\Imports\Workbooks\WorkbookImports;
use App\Domain\Employment\Jobs\RunWorkbookImport;
use App\Domain\Organisation\Models\Level;
use App\Domain\Platform\Services\FeatureFlags;
use App\Filament\Pages\MasterImport;
use App\Filament\Pages\RecentUploads;
use App\Support\Observability\QueueHeartbeat;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
 * Master uploads: a workbook being checked says where it stands — waiting for the background worker, reading, checking
 * worksheet n of m — with its times and the time left, a Refresh that works, and a way through when no worker takes it
 * or it stops part-way. The same file is not taken twice while its first copy is checked.
 */

beforeEach(function () {
    $this->travelTo('2026-12-02 12:24:00');
    Storage::fake('local');
    // A real queue (jobs wait for a worker); Queue::fake() in each test keeps them from running.
    config(['humiq.documents.disk' => 'local', 'humiq.imports.workbooks.queue' => true, 'queue.default' => 'database']);
    CheckProgress::flush();
    QueueHeartbeat::reset();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    app(FeatureFlags::class)->setForTenant($this->tenant, EmployeeImports::FEATURE, true, platformAdmin(), 'Data migration agreed');
});

/** An organisation workbook (.xlsx bytes) with these levels and departments. */
function progressWorkbookBytes(int $levels = 3): string
{
    $local = tempnam(sys_get_temp_dir(), 'cp').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($local);
    $writer->getCurrentSheet()->setName('Levels');
    $writer->addRow(Row::fromValues(['Code', 'Name', 'Rank']));
    for ($i = 1; $i <= $levels; $i++) {
        $writer->addRow(Row::fromValues(["LP{$i}", "Level {$i}", $i]));
    }
    $writer->addNewSheetAndMakeItCurrent()->setName('Grades');
    $writer->addRow(Row::fromValues(['Code', 'Name', 'Level code']));
    $writer->addRow(Row::fromValues(['GP1', 'Grade one', 'LP1']));
    $writer->close();
    $bytes = (string) file_get_contents($local);
    @unlink($local);

    return $bytes;
}

/** A workbook uploaded and queued for its check (the queue is faked: no worker takes it). */
function queuedWorkbook($user): EmployeeImport
{
    $path = EmployeeImports::directory().'/'.uniqid('cp').'.xlsx';
    Storage::disk('local')->put($path, progressWorkbookBytes());
    $import = ImportTypes::register(WorkbookCatalogue::type('organisation'), $path, 'org.xlsx', $user, ['mode' => 'both']);

    return app(WorkbookImports::class)->queueCheck($import);
}

it('keeps where a check stands on the upload, quietly, from queued to done', function () {
    Queue::fake();
    $import = queuedWorkbook($this->hr);

    $check = $import->options['check'];
    expect($check['stage'])->toBe(CheckProgress::QUEUED)->and($check['token'])->toBeString()->and($check['how'])->toBe('queue')
        ->and(WorkbookImports::checking($import))->toBeTrue();
    Queue::assertPushed(RunWorkbookImport::class, fn (RunWorkbookImport $job) => $job->phase === RunWorkbookImport::CHECK && $job->token === $check['token']);

    $view = CheckProgress::view($import);
    expect($view['title'])->toBe('Waiting for the background worker')->and($view['percent'])->toBeNull()
        ->and($view['eta_label'])->toEndWith('once started')->and($view['state'])->toBe('running');

    $audits = $import->auditEvents()->count();
    $this->travel(5)->seconds();
    (new RunWorkbookImport($import->id, RunWorkbookImport::CHECK, $check['token']))->handle(app(WorkbookImports::class));

    $import->refresh();
    $done = $import->options['check'];
    expect($import->status)->toBe('validated')->and(WorkbookImports::checking($import))->toBeFalse()
        ->and($done['stage'])->toBe(CheckProgress::DONE)->and($done['rows'])->toBe(4)->and($done['sheets'])->toBe(2)
        ->and($done['check_sheets'])->toBe(2)->and($done['started_at'])->not->toBeNull()->and($done['finished_at'])->not->toBeNull()
        ->and($done['seconds'])->toBeGreaterThanOrEqual(1)
        // Progress is not a change to the upload: only the status changes are audited.
        ->and($import->auditEvents()->count() - $audits)->toBeLessThanOrEqual(2);
});

it('says plainly that no worker has taken the check, and checks it on the page instead', function () {
    Queue::fake();
    $import = queuedWorkbook($this->hr);

    Livewire::test(MasterImport::class, ['upload' => $import->id])
        ->assertSee('Live status')->assertSee('Waiting for the background worker')->assertSee('Refresh')
        ->assertSee('Uploaded')->assertSee('Not yet')->assertSee('Time left')
        ->assertDontSee('Check it here now')
        ->call('refreshStatus')->assertSee('Waiting for the background worker');

    $this->travel(2)->minutes();
    $view = CheckProgress::view($import->refresh());
    expect($view['state'])->toBe('waiting')->and($view['worker'])->toBe('unknown')->and($view['can_check_here'])->toBeTrue();

    Livewire::test(MasterImport::class, ['upload' => $import->id])
        ->assertSee('Not started yet: waiting for the background worker')->assertSee('No background worker is running')
        ->assertSee('waiting 2 min')->assertSee('Check it here now')
        ->call('checkHere')
        ->assertNotified('Checked')->assertSee('Every row checked out');

    $import->refresh();
    expect($import->status)->toBe('validated')->and($import->options['check']['how'])->toBe('here')->and((int) $import->create_count)->toBe(4);

    // The queued job reaches a worker later: it was replaced, so it does nothing (no second set of worksheets).
    $children = EmployeeImport::query()->where('parent_id', $import->id)->count();
    Queue::assertPushed(RunWorkbookImport::class, function (RunWorkbookImport $job) {
        $job->handle(app(WorkbookImports::class));

        return true;
    });
    expect(EmployeeImport::query()->where('parent_id', $import->id)->count())->toBe($children)->and($import->refresh()->status)->toBe('validated');
});

it('tells a busy worker from a missing one', function () {
    Queue::fake();
    $import = queuedWorkbook($this->hr);
    $this->travel(90)->seconds();
    QueueHeartbeat::beat();

    $view = CheckProgress::view($import->refresh());
    expect($view['worker'])->toBe('running')->and($view['detail'])->toContain('busy with other work');
    Livewire::test(MasterImport::class, ['upload' => $import->id])->assertSee('It is in the queue');
});

it('shows the worksheet being checked, how far it got and the time left, and calls a silent check stopped', function () {
    Queue::fake();
    $import = queuedWorkbook($this->hr);
    $this->travel(3)->seconds();
    CheckProgress::mark($import, ['stage' => CheckProgress::READING, 'started_at' => now()->toIso8601String()]);
    $this->travel(20)->seconds();
    CheckProgress::mark($import, ['stage' => CheckProgress::CHECKING, 'rows' => 400, 'sheets' => 3, 'check_sheets' => 3, 'rows_staged' => 400,
        'sheet' => 'Grades', 'sheet_no' => 2, 'sheet_rows' => 100, 'rows_checked' => 300]);

    $view = CheckProgress::view($import->refresh());
    expect($view['title'])->toBe('Checking worksheet 2 of 3: Grades')->and($view['detail'])->toContain('300 of 400 rows checked')
        ->and($view['percent'])->toBe(85)->and($view['elapsed'])->toBe(20)->and($view['eta'])->toBe(4)->and($view['eta_label'])->toBe('a few seconds left')
        ->and(collect($view['steps'])->pluck('state', 'key')->all())->toBe(['uploaded' => 'done', 'queued' => 'done', 'reading' => 'done', 'staging' => 'done', 'checking' => 'current', 'done' => 'todo']);

    Livewire::test(RecentUploads::class)->assertSee('Checking')->assertSee('Checking worksheet 2 of 3');

    // Ten minutes without news: stopped, with the way to start it again.
    $this->travel(11)->minutes();
    $view = CheckProgress::view($import->refresh());
    expect($view['state'])->toBe('stopped')->and($view['title'])->toBe('The check has stopped responding');
    Livewire::test(MasterImport::class, ['upload' => $import->id])
        ->assertSee('The check has stopped responding')->assertSee('Queue it again')
        ->call('checkAgain')->assertNotified('Queued again');

    $import->refresh();
    expect($import->options['check']['stage'])->toBe(CheckProgress::QUEUED)->and($import->options['check']['attempt'])->toBe(2);
    Queue::assertPushed(RunWorkbookImport::class, 2);
    Livewire::test(RecentUploads::class)->assertSee('Checking')->assertDontSee('Check stopped');
});

it('does not start a running check again, nor let an older attempt mark it failed', function () {
    Queue::fake();
    $import = queuedWorkbook($this->hr);
    $old = $import->options['check']['token'];
    CheckProgress::mark($import, ['stage' => CheckProgress::READING, 'started_at' => now()->toIso8601String()]);

    expect(fn () => app(WorkbookImports::class)->restartCheck($import->refresh(), true))->toThrow(RuntimeException::class, 'just started');

    $this->travel(15)->minutes();
    app(WorkbookImports::class)->restartCheck($import->refresh(), false);
    (new RunWorkbookImport($import->id, RunWorkbookImport::CHECK, $old))->failed(new RuntimeException('worker killed'));

    $import->refresh();
    expect($import->status)->toBe('uploaded')->and(WorkbookImports::checking($import))->toBeTrue()->and($import->options['check']['token'])->not->toBe($old);
});

it('does not take the same file twice while its first copy is being checked, and points at it on the upload step', function () {
    Queue::fake();
    $bytes = progressWorkbookBytes();
    $page = Livewire::test(MasterImport::class, ['workbook' => 'organisation'])
        ->fillForm(['mode' => 'both', 'file' => UploadedFile::fake()->createWithContent('org.xlsx', $bytes)])
        ->call('uploadAndCheck');
    $first = EmployeeImport::query()->where('type', 'workbook_organisation')->sole();
    $page->assertRedirect(MasterImport::getUrl(['upload' => $first->id]));
    expect($first->options['checksum'] ?? null)->toBeString();

    Livewire::test(MasterImport::class, ['workbook' => 'organisation'])
        ->assertSee('Still being checked:')->assertSee('See its live status')
        ->fillForm(['mode' => 'both', 'file' => UploadedFile::fake()->createWithContent('org.xlsx', $bytes)])
        ->call('uploadAndCheck')
        ->assertNotified('This workbook is already being checked')
        ->assertRedirect(MasterImport::getUrl(['upload' => $first->id]));
    expect(EmployeeImport::query()->where('type', 'workbook_organisation')->count())->toBe(1);

    // A different file is a new upload.
    Livewire::test(MasterImport::class, ['workbook' => 'organisation'])
        ->fillForm(['mode' => 'both', 'file' => UploadedFile::fake()->createWithContent('org.xlsx', progressWorkbookBytes(5))])
        ->call('uploadAndCheck');
    expect(EmployeeImport::query()->where('type', 'workbook_organisation')->count())->toBe(2);
});

it('lists uploads with their status in words next to the file, refreshes on demand and follows a check by itself', function () {
    Queue::fake();
    $import = queuedWorkbook($this->hr);
    $this->travel(2)->minutes();

    $page = Livewire::test(RecentUploads::class)
        ->assertSee('Waiting for worker')->assertSee('Not started: no worker for 2 min')
        ->assertTableActionExists('refresh')->callTableAction('refresh')
        ->assertSeeHtml('wire:poll.5s');
    $columns = array_keys($page->instance()->getTable()->getColumns());
    expect(array_search('status', $columns, true))->toBe(array_search('original_name', $columns, true) + 1);

    app(WorkbookImports::class)->restartCheck($import->refresh(), true);
    Livewire::test(RecentUploads::class)->assertSee('Checked')->assertDontSee('Waiting for worker')->assertDontSeeHtml('wire:poll.5s');
    expect(Level::query()->where('code', 'LP1')->exists())->toBeFalse();
});

it('notes that a queue worker is alive at most every half minute', function () {
    Cache::forget(QueueHeartbeat::KEY);
    expect(QueueHeartbeat::age())->toBeNull()->and(QueueHeartbeat::alive())->toBeFalse();

    event(new Looping('database', 'default'));
    expect(QueueHeartbeat::age())->toBe(0)->and(QueueHeartbeat::alive())->toBeTrue();

    $this->travel(10)->seconds();
    QueueHeartbeat::beat();
    expect(QueueHeartbeat::age())->toBe(10);

    $this->travel(4)->minutes();
    expect(QueueHeartbeat::alive())->toBeFalse();
});
