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
use App\Livewire\Resolution\ReferenceReview;
use App\Support\Observability\QueueHeartbeat;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Bus;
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
    // The web server's fallback (no worker: it checks the workbook itself) has tests of its own below.
    config(['humiq.documents.disk' => 'local', 'humiq.imports.workbooks.queue' => true, 'queue.default' => 'database', 'humiq.imports.workbooks.web_fallback' => false]);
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

    // A different file is a new upload, even with the same name and size (its content differs).
    $other = progressWorkbookBytes(5);
    $first->forceFill(['size_bytes' => strlen($other)])->saveQuietly();
    Livewire::test(MasterImport::class, ['workbook' => 'organisation'])
        ->fillForm(['mode' => 'both', 'file' => UploadedFile::fake()->createWithContent('org.xlsx', $other)])
        ->call('uploadAndCheck')->assertNotNotified('This workbook is already being checked');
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

    // A job run inside a web request (the sync queue) is not a worker: it never says one is alive.
    $job = Mockery::mock(Job::class);
    $job->allows('payload')->andReturn([]);
    event(new JobProcessing('sync', $job));
    expect(QueueHeartbeat::age())->toBeNull();

    event(new Looping('database', 'default'));
    expect(QueueHeartbeat::age())->toBe(0)->and(QueueHeartbeat::alive())->toBeTrue();

    $this->travel(10)->seconds();
    QueueHeartbeat::beat();
    expect(QueueHeartbeat::age())->toBe(10);

    $this->travel(4)->minutes();
    expect(QueueHeartbeat::alive())->toBeFalse();
});

/** A workbook (.xlsx bytes) of these worksheets: title => rows, the first row the header. */
function namesWorkbookBytes(array $sheets): string
{
    $local = tempnam(sys_get_temp_dir(), 'nf').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($local);
    $first = true;
    foreach ($sheets as $title => $rows) {
        ($first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent())->setName($title);
        $first = false;
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
    }
    $writer->close();
    $bytes = (string) file_get_contents($local);
    @unlink($local);

    return $bytes;
}

it('lets the web server check the workbook itself when no background worker is running', function () {
    config(['humiq.imports.workbooks.web_fallback' => true]);
    Bus::fake([RunWorkbookImport::class]);

    $import = queuedWorkbook($this->hr);
    $token = $import->options['check']['token'];
    // Queued as ever, and run by the web server once the page has answered; whichever starts first does it.
    Bus::assertDispatched(RunWorkbookImport::class, fn (RunWorkbookImport $job) => $job->token === $token);
    Bus::assertDispatchedAfterResponse(RunWorkbookImport::class, fn (RunWorkbookImport $job) => $job->token === $token);
    expect($import->options['check']['how'])->toBe('web')->and(CheckProgress::view($import))
        ->title->toBe('Starting the check')->worker->toBe('here');

    // A worker that reports takes the checks again: nothing runs on the web server.
    QueueHeartbeat::beat();
    $second = queuedWorkbook($this->hr);
    expect($second->options['check']['how'])->toBe('queue');
    Bus::assertNotDispatchedAfterResponse(RunWorkbookImport::class, fn (RunWorkbookImport $job) => $job->token === $second->options['check']['token']);

    // Nor for a workbook too large for a web process.
    Cache::forget(QueueHeartbeat::KEY);
    config(['humiq.imports.workbooks.check_here_max_kb' => 1]);
    expect(queuedWorkbook($this->hr)->options['check']['how'])->toBe('queue');
});

it('lets the web server run an approved workbook too when no background worker is running', function () {
    config(['humiq.imports.workbooks.queue' => false]);
    $import = queuedWorkbook($this->hr); // checked in the request
    config(['humiq.imports.workbooks.queue' => true, 'humiq.imports.workbooks.web_fallback' => true]);
    Bus::fake([RunWorkbookImport::class]);
    $service = app(WorkbookImports::class);
    $service->start($service->approve($import->refresh(), $this->hr, 'ok'), $this->hr);

    Bus::assertDispatched(RunWorkbookImport::class, fn (RunWorkbookImport $job) => $job->phase === RunWorkbookImport::RUN);
    Bus::assertDispatchedAfterResponse(RunWorkbookImport::class, fn (RunWorkbookImport $job) => $job->phase === RunWorkbookImport::RUN);
});

it('asks for the names first, settles them in bulk, then checks the rows once without reading the workbook again', function () {
    config(['humiq.imports.workbooks.queue' => false]);
    Level::query()->create(['code' => 'SNR', 'name' => 'Senior', 'status' => 'active']);
    $path = EmployeeImports::directory().'/names-first.xlsx';
    Storage::disk('local')->put($path, namesWorkbookBytes(['Grades' => [
        ['Code', 'Name', 'Level code'],
        ['GA', 'Grade A', 'Principal'], ['GB', 'Grade B', 'Principal'], ['GC', 'Grade C', 'Senor'], ['GD', '', 'Senior'],
    ]]));
    $import = app(WorkbookImports::class)->queueCheck(ImportTypes::register(WorkbookCatalogue::type('organisation'), $path, 'names.xlsx', $this->hr, ['mode' => 'both']));

    // One line per name, however many rows use it; the rows wait until the names are settled.
    $names = WorkbookImports::names($import);
    expect($import->status)->toBe('validated')->and($names)->decide->toBe(2)->decide_rows->toBe(3)->first->toBeTrue();
    $page = Livewire::test(MasterImport::class, ['upload' => $import->id])
        ->assertSee('2 names in your workbook are not in HumIQ yet')->assertSee('Match the names in your file')
        ->assertSee('Principal')->assertSee('Senor')->assertDontSee('Worksheets, in the order they run')->assertDontSee('Approve and import');
    expect($page->instance()->step())->toBe(2)->and($page->instance()->canApprove())->toBeFalse();

    $sheet = EmployeeImport::query()->where('parent_id', $import->id)->where('status', '!=', 'discarded')->sole();
    Livewire::test(ReferenceReview::class, ['report' => $import->options['references'], 'scope' => 'employee_imports:'.$import->id, 'namesFirst' => true])
        ->call('decideAll', '*', 'new')->call('decideAll', '*', 'suggested')->call('apply')
        ->assertDispatched('references-resolved', scope: 'employee_imports:'.$import->id, applied: true);
    $page->dispatch('references-resolved', scope: 'employee_imports:'.$import->id, key: '', applied: true);

    $import->refresh();
    $sheet->refresh();
    $grades = $sheet->rows()->orderBy('row_number')->pluck('action')->all();
    expect(Level::query()->where('name', 'Principal')->exists())->toBeTrue()
        // The same worksheet upload, checked again: the workbook was not read again.
        ->and(EmployeeImport::query()->where('parent_id', $import->id)->where('status', '!=', 'discarded')->sole()->id)->toBe($sheet->id)
        ->and($import->options['check']['reread'])->toBeFalse()
        // Principal is a level now (its code, made from the name, is what the file typed); "Senor" means Senior in this upload.
        ->and(WorkbookImports::names($import))->decide->toBe(0)->settled->toBe(1)->first->toBeFalse()
        ->and($grades)->toBe(['create', 'create', 'create', 'error'])
        // What is left is a real error, grouped by kind.
        ->and($import->options['error_kinds'])->toHaveCount(1)->and($import->options['error_kinds'][0])->rows->toBe(1)->sheets->toBe(['Grades' => [5]]);

    $page->assertSee('What to fix, most common first')->assertSee('Worksheets, in the order they run')->assertSee('1 settled by you')->assertSee('Approve and import 3');
    expect($page->instance()->step())->toBe(3);
});

it('moves on to the rows without deciding, and back to the names', function () {
    config(['humiq.imports.workbooks.queue' => false]);
    $path = EmployeeImports::directory().'/skip.xlsx';
    Storage::disk('local')->put($path, namesWorkbookBytes(['Grades' => [['Code', 'Name', 'Level code'], ['GA', 'Grade A', 'Principal']]]));
    $import = app(WorkbookImports::class)->queueCheck(ImportTypes::register(WorkbookCatalogue::type('organisation'), $path, 'skip.xlsx', $this->hr, ['mode' => 'both']));

    $page = Livewire::test(MasterImport::class, ['upload' => $import->id])->assertSee('Match the names in your file')
        ->dispatch('references-skipped', scope: 'employee_imports:'.$import->id)
        ->assertSee('Worksheets, in the order they run')->assertSee('1 left to decide')->assertSee('Match the 1 name left');
    expect(WorkbookImports::names($import->refresh())['first'])->toBeFalse();

    $page->call('matchNames')->assertSee('Match the names in your file');
    expect(WorkbookImports::names($import->refresh())['first'])->toBeTrue();
});

it('groups the rows with errors by what is wrong, without their own values', function () {
    expect(WorkbookImports::errorKind("Work e-mail 'asha@markedge.in' also appears in row 12."))->toBe("Work e-mail '…' also appears in row ….")
        ->and(WorkbookImports::errorKind('Rows 4, 5 and 9 repeat the code "GA".'))->toBe('Rows … repeat the code "…".')
        ->and(WorkbookImports::errorKind('Date of joining is required.'))->toBe('Date of joining is required.');
});
