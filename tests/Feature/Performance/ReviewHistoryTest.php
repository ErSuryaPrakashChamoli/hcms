<?php

use App\Domain\Performance\Models\Appraisal;
use App\Domain\Performance\Models\PerformanceCycle;
use App\Domain\Performance\Services\Appraisals;
use App\Domain\Performance\Services\CareerPassport;
use App\Domain\Performance\Services\PerformanceOutcomes;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Employees\RelationManagers\PerformanceRelationManager;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PerformanceTestHelpers.php';

/*
| Go-live capability review: review history across cycles. One person's final ratings from two closed cycles are both
| kept and read back — on the talent profile (Career Passport), through the outcome contract per cycle, and on the
| Employee 360 Performance tab — newest first; closing a later cycle never changes the earlier one.
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->manager = activeEmployee(null, ['performance.team', 'performance.review', 'performance.feedback', 'task.view']);
    $this->employee = activeEmployee($this->manager);
    $this->appraisals = app(Appraisals::class);
});

/**
 * A final-rating-only cycle over the period, launched, every appraisal finalized (the employee's with $rating, others 3)
 * and closed (the final stage is the last one).
 */
function reviewHistoryClosedCycle(string $code, string $start, string $end, float $rating): PerformanceCycle
{
    $appraisals = app(Appraisals::class);
    $cycle = $appraisals->launch(draftCycle(['name' => "{$code} annual", 'code' => $code, 'period_start' => $start, 'period_end' => $end,
        'stages' => [['key' => 'final', 'name' => 'Final rating', 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-31']]]), test()->hr);
    foreach (Appraisal::query()->where('performance_cycle_id', $cycle->id)->get() as $appraisal) {
        $appraisals->finalize($appraisal, test()->hr, $appraisal->employee_id === test()->employee->id ? $rating : 3.0);
    }

    return $appraisals->advance($cycle->refresh(), test()->hr);
}

it('keeps both closed cycles\' final ratings for one person and reads them back newest first', function () {
    $fy25 = reviewHistoryClosedCycle('FY25', '2025-04-01', '2026-03-31', 3.0);
    $earlier = Appraisal::query()->where('performance_cycle_id', $fy25->id)->where('employee_id', $this->employee->id)->sole();
    expect($fy25->status)->toBe('closed')->and($earlier->isLocked())->toBeTrue();
    $kept = $earlier->only(['final_rating', 'final_label', 'status', 'finalized_at', 'published_at', 'locked_at']);

    $this->travelTo('2026-10-12 09:00:00');
    $fy26 = reviewHistoryClosedCycle('FY26', '2026-04-01', '2027-03-31', 5.0);
    $later = Appraisal::query()->where('performance_cycle_id', $fy26->id)->where('employee_id', $this->employee->id)->sole();
    expect($fy26->status)->toBe('closed')->and($later->id)->not->toBe($earlier->id);

    // The later cycle is a new appraisal: the earlier one is exactly as it was when its cycle closed.
    expect(Appraisal::query()->where('employee_id', $this->employee->id)->count())->toBe(2)
        ->and($earlier->refresh()->only(['final_rating', 'final_label', 'status', 'finalized_at', 'published_at', 'locked_at']))->toEqual($kept)
        ->and((float) $earlier->final_rating)->toBe(3.0)
        ->and((float) $later->final_rating)->toBe(5.0);

    // Talent profile (Career Passport): both cycles, newest first.
    $history = collect(app(CareerPassport::class)->build($this->employee->refresh())['performance'])
        ->map(fn (array $row) => [$row['cycle'], $row['period_end'], $row['rating'], $row['label']])->all();
    expect($history)->toBe([
        ['FY26 annual', '2027-03-31', 5.0, 'Exceptional'],
        ['FY25 annual', '2026-03-31', 3.0, 'Meets Expectations'],
    ]);

    // The outcome contract answers per cycle, each with its own rating.
    $outcomes = app(PerformanceOutcomes::class);
    expect($outcomes->finalOutcome($this->employee->id, $fy25->id))->toMatchArray(['cycle_code' => 'FY25', 'period_end' => '2026-03-31', 'final_rating' => 3.0, 'final_label' => 'Meets Expectations'])
        ->and($outcomes->finalOutcome($this->employee->id, $fy26->id))->toMatchArray(['cycle_code' => 'FY26', 'period_end' => '2027-03-31', 'final_rating' => 5.0, 'final_label' => 'Exceptional']);

    // Employee 360 → Performance: both appraisals, newest first, each with its own final rating.
    Livewire::test(PerformanceRelationManager::class, ['ownerRecord' => $this->employee, 'pageClass' => ViewEmployee::class])
        ->assertCanSeeTableRecords([$later, $earlier], inOrder: true)
        ->assertTableColumnStateSet('final_rating', '3.00', $earlier)
        ->assertTableColumnStateSet('final_rating', '5.00', $later)
        ->assertTableColumnStateSet('final_label', 'Meets Expectations', $earlier)
        ->assertTableColumnStateSet('final_label', 'Exceptional', $later);

    // The earlier, closed cycle's rating cannot be changed afterwards.
    expect(fn () => $this->appraisals->finalize($earlier, $this->hr, 1.0))->toThrow(RuntimeException::class)
        ->and(fn () => $earlier->update(['final_rating' => 1.0]))->toThrow(RuntimeException::class, 'locked')
        ->and((float) $earlier->refresh()->final_rating)->toBe(3.0);
});
