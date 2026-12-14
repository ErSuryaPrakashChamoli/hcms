<?php

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Career\Services\CareerArchitecture;
use App\Domain\Career\Services\SkillMatrix;
use App\Domain\Employment\Actions\AssignPositionAction;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\Location;
use App\Domain\People\Models\Skill;
use App\Domain\Skills\Services\SkillProfiles;
use App\Filament\Pages\SkillMatrixPage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';
require_once __DIR__.'/../Workforce/WorkforceTestHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-10-05 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->org = workforceOrg();
    $this->north = Location::factory()->create(['company_id' => $this->org['company']->id, 'name' => 'North']);
    $this->south = Location::factory()->create(['company_id' => $this->org['company']->id, 'name' => 'South']);
    $this->engineer = Designation::query()->create(['name' => 'Data Engineer', 'code' => 'DENG']);
    $this->sql = Skill::create(['name' => 'SQL', 'code' => 'SQL', 'skill_type' => 'technical']);
    $this->excel = Skill::create(['name' => 'Excel', 'code' => 'XLS', 'skill_type' => 'technical']);
    app(CareerArchitecture::class)->publishRequirements($this->engineer, null, ['skills' => [['skill_id' => $this->sql->id, 'level' => 3], ['skill_id' => $this->excel->id, 'level' => 2]]], '2026-01-01', $this->admin);

    // Mira manages Asha, Ben and Dev (south); Cy is in the same department (north) but reports to nobody here.
    $this->mira = activeEmployee(null, ['skills.self', 'skills.assess', 'skills.export']);
    $this->asha = activeEmployee($this->mira, ['skills.self']);
    $this->ben = activeEmployee($this->mira, ['skills.self']);
    $this->dev = activeEmployee($this->mira, ['skills.self']);
    $this->cy = activeEmployee(null, ['skills.self', 'skills.assess']);
    $department = $this->org['department']->nodeable_id;
    foreach ([[$this->asha, $this->south], [$this->ben, $this->south], [$this->dev, $this->south], [$this->cy, $this->north]] as [$employee, $location]) {
        app(AssignPositionAction::class)->handle($employee, ['designation_id' => $this->engineer->id, 'department_id' => $department, 'location_id' => $location->id], 'transfer', '2026-02-01', 'Placed');
    }
    $profiles = app(SkillProfiles::class);
    foreach ([[$this->asha, $this->sql, 3], [$this->asha, $this->excel, 1], [$this->ben, $this->sql, 1], [$this->dev, $this->sql, 3], [$this->dev, $this->excel, 2], [$this->cy, $this->sql, 2]] as [$employee, $skill, $level]) {
        $profiles->declare($employee->refresh(), $skill->id, $level, null, $employee->user);
    }
    $this->matrix = app(SkillMatrix::class);
    $this->codes = fn (array $m) => collect($m['rows'])->pluck('code')->sort()->values()->all();
    $this->sorted = fn (...$employees) => collect($employees)->pluck('employee_code')->sort()->values()->all();
});

it('shows a manager only their own team, whatever the unit filter, with colour states per cell', function () {
    $m = $this->matrix->build($this->mira->user);
    expect($m['scope'])->toBe('team')
        ->and(($this->codes)($m))->toBe(($this->sorted)($this->asha, $this->ben, $this->dev))
        ->and(array_column($m['skills'], 'name'))->toBe(['Excel', 'SQL'])
        ->and(($this->codes)($this->matrix->build($this->mira->user, ['organisation_node_id' => $this->org['department']->id])))->toBe(($this->sorted)($this->asha, $this->ben, $this->dev));

    $rows = collect($m['rows'])->keyBy('code');
    $asha = $rows[$this->asha->employee_code];
    $ben = $rows[$this->ben->employee_code];
    expect($asha['cells'][$this->sql->id]['state'])->toBe('met')
        ->and($asha['cells'][$this->excel->id]['state'])->toBe('minor')
        ->and($asha['cells'][$this->excel->id]['gap'])->toEqual(1.0)
        ->and($asha['cells'][$this->sql->id]['basis'])->toBe('self')
        ->and($ben['cells'][$this->sql->id]['state'])->toBe('major')
        ->and($ben['cells'][$this->excel->id]['state'])->toBe('missing')
        ->and([$asha['gaps'], $ben['gaps'], $rows[$this->dev->employee_code]['gaps']])->toBe([1, 2, 0])
        ->and(collect($m['skills'])->firstWhere('name', 'SQL'))->toMatchArray(['required_for' => 3, 'met' => 2, 'gaps' => 1])
        ->and(($this->codes)($this->matrix->build($this->mira->user, ['gaps_only' => true])))->toBe(($this->sorted)($this->asha, $this->ben))
        ->and(array_column($this->matrix->build($this->mira->user, ['skill_ids' => [$this->sql->id]])['skills'], 'name'))->toBe(['SQL']);

    // Assessing skills without anyone to manage, or only self-service, opens no matrix.
    expect($this->matrix->scopeFor($this->cy->user))->toBeNull()
        ->and($this->matrix->scopeFor($this->asha->user))->toBeNull()
        ->and(fn () => $this->matrix->build($this->asha->user))->toThrow(RuntimeException::class);

    $this->actingAs($this->mira->user);
    $this->get(SkillMatrixPage::getUrl())->assertOk()->assertSee($this->asha->employee_code)->assertDontSee($this->cy->employee_code);
    Livewire::test(SkillMatrixPage::class)->set('gapsOnly', true)->assertSee($this->ben->employee_code)->assertDontSee($this->dev->employee_code);
    $this->actingAs($this->asha->user);
    $this->get(SkillMatrixPage::getUrl())->assertForbidden();
    $this->actingAs($this->cy->user);
    $this->get(SkillMatrixPage::getUrl())->assertForbidden();
});

it('shows HR the people inside their access scope', function () {
    $hr = tenantUser($this->tenant, ['skills.view']);
    app(AccessScopes::class)->assign($hr, ['location' => [$this->north->id]]);
    $m = $this->matrix->build($hr->fresh());
    expect($m['scope'])->toBe('organisation')->and(($this->codes)($m))->toBe([$this->cy->employee_code]);

    $everyone = ($this->codes)($this->matrix->build($this->admin));
    expect($everyone)->toContain($this->asha->employee_code, $this->cy->employee_code);
});

it('exports only with skills.export, audited, and only the people the viewer may see', function () {
    $hr = tenantUser($this->tenant, ['skills.view']);
    $exportOnly = tenantUser($this->tenant, ['skills.export']);
    expect(fn () => $this->matrix->export($hr))->toThrow(RuntimeException::class, 'Exporting the skill matrix needs')
        ->and(fn () => $this->matrix->export($exportOnly))->toThrow(RuntimeException::class)
        ->and(AuditEvent::query()->where('action', AuditAction::Export->value)->where('module', 'skills')->exists())->toBeFalse();

    $csv = $this->matrix->export($this->mira->user, ['gaps_only' => true]);
    expect($csv)->toContain('"Employee code",Name,Role')->toContain('SQL: required')->toContain($this->asha->employee_code)->toContain($this->ben->employee_code)
        ->not->toContain($this->cy->employee_code)->not->toContain($this->dev->employee_code);
    $event = AuditEvent::query()->where('action', AuditAction::Export->value)->where('module', 'skills')->sole();
    expect((int) $event->actor_id)->toBe($this->mira->user->id)
        ->and($event->metadata)->toMatchArray(['export' => 'skill_matrix', 'scope' => 'team', 'rows' => 2, 'filters' => ['gaps_only']]);

    $this->actingAs($hr);
    Livewire::test(SkillMatrixPage::class)->assertActionHidden('export');
    $this->actingAs($this->mira->user);
    Livewire::test(SkillMatrixPage::class)->assertActionVisible('export')->callAction('export')->assertFileDownloaded('skill-matrix-2026-10-05.csv');
});
