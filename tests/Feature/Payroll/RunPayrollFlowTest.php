<?php

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\PayrollRunProgress;
use App\Domain\Payroll\Services\PayrollRunReview;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\PayrollRunStory;
use App\Domain\Payroll\Services\RunAdjustments;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\RunPayroll;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

require_once __DIR__.'/../HroneParity/DataImport/Di4Helpers.php';

/*
| Owner, 2026-12-30: Run payroll as one guided flow. One next thing to do on every step, the result explained (where the
| money goes, why it moved, who is in it), each calculation kept beside the one before, and how far a calculation has come.
*/

beforeEach(function () {
    $this->travelTo('2026-10-03 10:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->approver = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->company = payrollCompany();
    app(SettingsRepository::class)->set('payroll.run.attendance_first', false);
    app(SettingsRepository::class)->set('payroll.run.checklist_required', false);
    $this->a = salariedEmployee(600000);
    $this->b = salariedEmployee(480000);
    $this->runs = app(PayrollRuns::class);
    $this->close = function (int $month): PayrollRun {
        $run = $this->runs->validate($this->runs->calculate($this->runs->open($this->company, 2026, $month, $this->hr), $this->hr));

        return $this->runs->finalize($this->runs->approve($run, $this->approver, 'ok'), $this->approver);
    };
    $this->page = fn (string $step = 'month') => Livewire::test(RunPayroll::class, ['company' => (string) $this->company->id, 'month' => '2026-09', 'step' => $step])->call('load');
});

it('offers one next thing to do from the start of the month until it is paid', function () {
    $next = fn ($page) => array_values(array_intersect_key($page->instance()->nextUp(), ['do' => 1, 'name' => 1]));
    $page = ($this->page)();
    expect($next($page))->toBe(['action', 'startRun']);

    $page->callAction('startRun')->set('step', 'calculate');
    expect($next($page))->toBe(['calculate', null]);
    $page->call('calculateNow')->assertNotified();
    expect($page->get('step'))->toBe('approve')->and($next($page))->toBe(['action', 'validate']);

    // Whoever prepared the run is told to wait; the other person approves.
    $page->callAction('validate');
    expect($next($page))->toBe(['none', null])->and($page->instance()->nextUp()['hint'])->toBe('Someone else has to approve it');
    $this->actingAs($this->approver);
    $page = ($this->page)('approve');
    expect($next($page))->toBe(['action', 'approve']);
    $page->callAction('approve');
    expect($next($page))->toBe(['action', 'finalize']);
    $page->callAction('finalize');
    expect($next($page))->toBe(['action', 'publishPayslips']);
    $page->callAction('publishPayslips');
    expect($next($page))->toBe(['action', 'markPaid']);
    $page->callAction('markPaid', data: ['paid_on' => '2026-10-03'])->assertDispatched('payroll-paid')->assertSeeHtml('data-finale');
    expect($next($page))->toBe(['month', '2026-10']);
    $page->call('openMonth', '2026-10')->assertSet('month', '2026-10')->assertSet('step', 'month');
});

it('sends a changed run back to be calculated, and shows what each calculation changed', function () {
    $run = $this->runs->calculate($this->runs->open($this->company, 2026, 9, $this->hr), $this->hr);
    $before = (float) $run->total('net');
    $this->travel(1)->minutes();
    app(RunAdjustments::class)->add($run, ['type' => 'reimbursement', 'name' => 'Travel'], [$this->a->id => 2500.0], $this->hr);

    $page = ($this->page)('calculate');
    expect($page->instance()->nextUp())->toMatchArray(['do' => 'calculate', 'label' => 'Calculate again']);
    $page->call('calculateNow');
    $history = $page->instance()->story()['history'];
    expect($history)->toHaveCount(2)->and($history[0]['change'])->toBe(2500.0)->and($history[1]['net'])->toBe($before)->and($history[1]['change'])->toBeNull()
        ->and($page->instance()->employees()['counts'])->toMatchArray(['all' => 2, 'added' => 1]);
    $page->set('step', 'calculate')->assertSeeHtml('data-history')->assertSee('+2,500.00');
});

it('explains the result with parts that add up', function () {
    ($this->close)(8);
    $c = salariedEmployee(360000);
    $run = $this->runs->open($this->company, 2026, 9, $this->hr);
    app(RunAdjustments::class)->add($run, ['type' => 'earning', 'name' => 'Bonus'], [$this->a->id => 30000.0], $this->hr);
    $run = $this->runs->calculate($run, $this->hr);
    $story = app(PayrollRunStory::class)->of($run);

    expect($story['cost'])->toBe(round((float) $run->total('employer_cost'), 2))->and(round(array_sum(array_column($story['split'], 'amount')), 2))->toBe($story['cost'])
        ->and(round($story['bridge']['from']['amount'] + array_sum(array_column($story['bridge']['steps'], 'amount')), 2))->toBe($story['bridge']['to'])
        ->and($story['bridge']['to'])->toBe(round((float) $run->total('net'), 2))
        ->and(collect($story['bridge']['steps'])->firstWhere('key', 'joined')['people'])->toBe(1)
        ->and(round(array_sum(array_column($story['departments'], 'cost')), 2))->toBe($story['cost'])
        ->and(array_column($story['trend'], 'label'))->toBe(['Aug 2026', 'Sep 2026']);

    $people = collect(app(PayrollRunStory::class)->people($run));
    expect($people->first()['code'])->toBe($this->a->employee_code)->and($people->first()['tags'])->toContain('changed', 'added')
        ->and($people->firstWhere('code', $c->employee_code)['tags'])->toContain('new')
        ->and(app(PayrollRunReview::class)->previousRun($run)->period->label())->toBe('Aug 2026');

    $page = ($this->page)('approve')->assertSee('Where the money goes')->assertSeeHtml('data-bridge')->assertSeeHtml('data-departments');
    $page->call('filterPeople', 'new');
    expect(array_column($page->instance()->employees()['rows'], 'code'))->toBe([$c->employee_code]);
    $page->call('filterPeople', 'all')->set('find', strtolower($this->b->employee_code));
    expect(array_column($page->instance()->employees()['rows'], 'code'))->toBe([$this->b->employee_code]);
});

it('opens a breakdown only for somebody in the open run, and downloads a ready layout', function () {
    $closed = ($this->close)(8);
    $run = $this->runs->calculate($this->runs->open($this->company, 2026, 9, $this->hr), $this->hr);
    $entry = fn (PayrollRun $r) => $r->entries()->where('employee_id', $this->a->id)->value('id');

    $page = ($this->page)('approve')->mountAction('breakdown', ['entry' => $entry($run)]);
    expect($page->instance()->getMountedAction()->getModalContent()->render())->toContain('data-section="earnings"');
    $other = ($this->page)('approve')->instance()->breakdownAction()->arguments(['entry' => $entry($closed)]);
    expect(fn () => $other->getModalContent())->toThrow(NotFoundHttpException::class);
    ($this->page)('approve')->callAction('layoutFile', arguments: ['layout' => 'salary', 'format' => 'csv'])->assertFileDownloaded();
});

it('counts a calculation as it goes, for people who may see the run', function () {
    $run = $this->runs->open($this->company, 2026, 9, $this->hr);
    $url = route('payroll-runs.progress', $run);
    $this->get($url)->assertOk()->assertJson(['running' => false]);
    $progress = app(PayrollRunProgress::class);
    $progress->report($run, 0, 2, 0.0);
    $this->get($url)->assertJson(['running' => true, 'done' => 0, 'total' => 2]);

    $this->actingAs(tenantUser($this->tenant, ['task.view']))->get($url)->assertForbidden();
    $this->actingAs($this->hr);
    $this->runs->calculate($run, $this->hr);
    expect($progress->of($run))->toBeNull();

    // A calculation that is refused leaves nothing running behind.
    $progress->report($run, 0, 2, 0.0);
    $run->update(['status' => 'approved']);
    expect(fn () => $this->runs->calculate($run, $this->hr))->toThrow(RuntimeException::class)->and($progress->of($run))->toBeNull();
});

it('shows each day of the month with how many people have it processed', function () {
    $day = AttendanceRecord::query()->create(['employee_id' => $this->a->id, 'date' => '2026-09-01', 'status' => 'present', 'processed_at' => now()]);
    $days = app(PayrollRunStory::class)->attendanceDays($this->company->id, CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-09-30'));
    expect($days)->toHaveCount(30)->and($days[0])->toMatchArray(['done' => 1, 'people' => 2, 'state' => 'part'])->and($days[1]['state'])->toBe('none')
        ->and($day->exists)->toBeTrue();
    ($this->page)('attendance')->assertSeeHtml('data-days')->assertSee('Tue 1 Sep: 1 of 2 processed');
});

it('does not calculate for somebody without the right', function () {
    $this->runs->open($this->company, 2026, 9, $this->hr);
    $this->actingAs(tenantUser($this->tenant, ['payroll.view', 'payroll.approve', 'employee.*']));
    ($this->page)('calculate')->call('calculateNow')->assertForbidden();
    expect(PayrollRun::query()->sole()->calculated_at)->toBeNull();
});
