<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Services\ApiKeys;
use App\Domain\Integration\Services\IntegrationMappings;
use App\Domain\Lifecycle\Models\EmployeeTimelineEntry;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Organisation\Models\Location;
use App\Filament\Pages\RecruitmentConnection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/RecruitmentTestHelpers.php';

/*
 * Hand-over contract 1.2 (docs/api/rms-handover-contract.md §4, §7a): the recruitment system reads the codes it may send,
 * sends them with the offer (and the variable pay and joining bonus), and HR's salary draft starts from exactly those.
 */

beforeEach(function () {
    $this->travelTo('2026-12-18 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India', 'legal_name' => 'Acme India Pvt Ltd']);
    $this->elsewhere = Company::factory()->create(['code' => 'ELSE', 'name' => 'Elsewhere']);
    Location::factory()->create(['code' => 'BLR', 'name' => 'Bengaluru', 'company_id' => $this->company->id]);
    Location::factory()->create(['code' => 'DXB', 'name' => 'Dubai', 'company_id' => $this->elsewhere->id]);
    $this->department = Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    $this->grade = Grade::factory()->create(['code' => 'G7', 'name' => 'Grade 7']);
    $this->rms = rmsConnection([$this->company->id], 'handed_over');
    $this->structure = SalaryStructure::query()->where('code', 'STANDARD')->sole();
    $this->masters = function (?string $key = null, string $code = 'rms') {
        actAsTenant(null);
        $response = $this->withHeader('X-Api-Key', $key ?? $this->rms['key'])->getJson("/api/v1/integrations/{$code}/masters");
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    $this->send = function (string $eventId, string $type, array $overrides = []) {
        $body = rmsBody($eventId, $type, rmsPayload(array_replace_recursive(['position' => ['location' => null, 'designation' => null, 'employment_type' => null],
            'handover' => ['reference' => 'HO-0001', 'handed_over_at' => '2026-12-18T09:00:00Z', 'preboarding_completed_at' => null]], $overrides)));
        actAsTenant(null);
        $response = $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $body, $eventId)), $body);
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    $this->draft = function (RecruitmentHandOver $handOver) {
        $this->actingAs(tenantUser($this->tenant, ['*']));

        return Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])->mountAction('draftSalary', ['handOver' => $handOver->id]);
    };
});

it('gives the connection the active records of its own companies, by code, with the values already mapped to them', function () {
    app(IntegrationMappings::class)->map($this->rms['system'], 'department', 'Tech', $this->department);
    Grade::factory()->create(['code' => 'OLD', 'name' => 'Retired grade', 'status' => 'inactive']);

    $data = ($this->masters)()->assertOk()->json('data');

    expect(collect($data['company'])->pluck('code')->all())->toBe(['ACME'])
        ->and($data['company'][0]['legal_name'])->toBe('Acme India Pvt Ltd')
        ->and(collect($data['location'])->pluck('code'))->toContain('BLR')->not->toContain('DXB')
        ->and(collect($data['department'])->firstWhere('code', 'ENG'))->toBe(['code' => 'ENG', 'name' => 'Engineering', 'companies' => null, 'aliases' => ['Tech']])
        ->and(collect($data['grade'])->pluck('code'))->toContain('G7')->not->toContain('OLD')
        ->and($data)->toHaveKeys(['designation', 'level', 'employment_type', 'salary_structure', 'generated_at']);
});

it('lists the salary structures a yearly CTC can be split by, with what they apply to and no amount', function () {
    approveStructureVersion('STANDARD', '2027-01-01', attributes: ['grade_ids' => [$this->grade->id]]);

    $structure = collect(($this->masters)()->assertOk()->json('data.salary_structure'))->firstWhere('code', 'STANDARD');

    expect(array_keys($structure))->toBe(['code', 'name', 'companies', 'aliases', 'versions'])
        ->and($structure['versions'])->toHaveCount(2)
        ->and($structure['versions'][0]['applies_to'])->toBe([])
        ->and($structure['versions'][0]['effective_to'])->toBe('2026-12-31')
        ->and($structure['versions'][1])->toBe(['effective_from' => '2027-01-01', 'effective_to' => null, 'currency' => 'INR', 'company' => null,
            'applies_to' => ['grade' => ['G7']], 'other_conditions' => []]);

    // Worked out from component amounts (no CTC to split), for another company only, or retired: not offered.
    $set = fn (array $values) => DB::table('salary_structure_versions')->where('salary_structure_id', $this->structure->id)->update($values);
    $listed = fn () => collect(($this->masters)()->json('data.salary_structure'))->contains('code', 'STANDARD');
    $set(['ctc_mode' => 'components']);
    expect($listed())->toBeFalse();
    $set(['ctc_mode' => 'ctc', 'company_id' => $this->elsewhere->id]);
    expect($listed())->toBeFalse();
    $set(['company_id' => null]);
    $this->structure->update(['status' => 'inactive']);
    expect($listed())->toBeFalse();
});

it('answers the lists to the connection\'s own key only', function () {
    $other = rmsConnection([$this->company->id], 'handed_over', code: 'rms2');
    ($this->masters)($other['key'])->assertForbidden();
    ($this->masters)(app(ApiKeys::class)->issue('writer', ['integrations.write'])['plaintext'])->assertForbidden();

    $tenantB = provisionTenant('B');
    actAsTenant($tenantB);
    $keyB = app(ApiKeys::class)->issue('B', ['integrations.read'])['plaintext'];
    ($this->masters)($keyB)->assertNotFound();
});

it('places the hire by the codes sent, whatever the names say, and falls back to the name for a code that is gone', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ['position' => ['company' => 'Some Trading Name', 'department' => 'Tech', 'grade' => 'Seven',
        'codes' => ['company' => 'ACME', 'department' => 'ENG', 'grade' => 'G7']]])->assertStatus(202);
    $handOver = RecruitmentHandOver::query()->sole();

    expect($handOver->status)->toBe('upcoming')
        ->and($handOver->position_ids)->toMatchArray(['company_id' => $this->company->id, 'department_id' => $this->department->id, 'grade_id' => $this->grade->id])
        ->and($handOver->position['codes'])->toBe(['company' => 'ACME', 'department' => 'ENG', 'grade' => 'G7']);

    $sales = Department::factory()->create(['code' => 'SAL', 'name' => 'Sales']);
    $this->travel(1)->minutes();
    ($this->send)('evt-2', 'offer.revised', ['position' => ['company' => 'Some Trading Name', 'department' => 'Sales', 'grade' => 'Seven',
        'codes' => ['company' => 'ACME', 'department' => 'GONE', 'grade' => 'G7']]])->assertStatus(202);

    expect(InboundEvent::query()->where('external_event_id', 'evt-2')->value('status'))->toBe('succeeded')
        ->and($handOver->refresh()->position_ids['department_id'])->toBe($sales->id)
        ->and(Employee::query()->where('source', 'rms')->count())->toBe(1);
});

it('never lets a code reach a company the connection may not hire into', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ['position' => ['company' => 'Acme India', 'codes' => ['company' => 'ELSE']]])->assertStatus(202);

    expect(InboundEvent::query()->sole()->result['rejected'])->toBe('company_not_permitted')->and(Employee::query()->where('source', 'rms')->count())->toBe(0);
});

it('keeps the variable pay and the joining bonus encrypted and out of the audit trail, and refuses more variable pay than CTC', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['ctc' => '1200000.00', 'variable_pay' => '200001.00', 'joining_bonus' => '54321.00']])->assertStatus(202);
    $handOver = RecruitmentHandOver::query()->sole();

    expect($handOver->offered_variable_pay)->toBe('200001.00')->and($handOver->offered_joining_bonus)->toBe('54321.00')
        ->and(DB::table('recruitment_hand_overs')->value('offered_variable_pay'))->not->toContain('200001')
        ->and(DB::table('recruitment_hand_overs')->value('offered_joining_bonus'))->not->toContain('54321')
        ->and(AuditEvent::query()->where('module', 'integration')->get()->toJson())->not->toContain('200001')->not->toContain('54321');

    $this->travel(1)->minutes();
    ($this->send)('evt-2', 'offer.revised', ['offer' => ['ctc' => '100.00', 'variable_pay' => '100.01']]);
    expect(InboundEvent::query()->where('external_event_id', 'evt-2')->sole()->result['rejected'])->toBe('invalid_payload')
        ->and($handOver->refresh()->offered_ctc)->toBe('1200000.00');
});

it('starts HR\'s salary draft from exactly what the recruitment system sent', function () {
    approveStructureVersion('STANDARD', '2026-12-19', attributes: ['grade_ids' => [$this->grade->id]]);
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['ctc' => '1200000.00', 'variable_pay' => '200000.00', 'joining_bonus' => '50000.00', 'salary_template' => 'STANDARD'],
        'position' => ['grade' => 'Grade 7', 'codes' => ['grade' => 'G7']]]);
    $handOver = RecruitmentHandOver::query()->sole();

    ($this->draft)($handOver)
        ->assertActionDataSet(['salary_structure_id' => $this->structure->id, 'ctc_annual' => '1200000.00', 'variable_target_annual' => '200000.00'])
        ->assertMountedActionModalSee('A joining bonus of 50,000.00 was also offered')
        ->assertMountedActionModalDontSee('does not apply to this joiner')
        ->callMountedAction()->assertHasNoErrors();

    $change = CompensationChange::query()->sole();
    expect($change->status)->toBe('draft')->and((float) $change->ctc_annual)->toBe(1200000.0)->and((float) $change->variable_target_annual)->toBe(200000.0)
        ->and($change->salary_structure_id)->toBe($this->structure->id)->and($change->currency)->toBe('INR');
});

it('proposes the structure HumIQ\'s own rules give the joiner when the recruitment system sent none, and refuses too much variable pay', function () {
    ($this->send)('evt-1', 'candidate.handed_over');
    $others = SalaryStructure::query()->where('code', '!=', 'STANDARD')->pluck('id');
    SalaryStructure::query()->whereKey($others)->update(['status' => 'inactive']);

    ($this->draft)(RecruitmentHandOver::query()->sole())->assertActionDataSet(['salary_structure_id' => $this->structure->id, 'variable_target_annual' => null])
        ->setActionData(['variable_target_annual' => 1200001])->callMountedAction()->assertHasActionErrors(['variable_target_annual']);
    expect(CompensationChange::query()->count())->toBe(0);
});

it('says so when the structure chosen in the recruitment system does not apply to the joiner', function () {
    approveStructureVersion('STANDARD', '2026-12-19', attributes: ['grade_ids' => [$this->grade->id]]);
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['salary_template' => 'STANDARD']]);

    ($this->draft)(RecruitmentHandOver::query()->sole())->assertMountedActionModalSee('does not apply to this joiner here');
});

it('follows a revised structure and pay, and tells HR on the joiner\'s timeline without the amounts', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['variable_pay' => '0.00', 'joining_bonus' => '0.00']]);
    $handOver = RecruitmentHandOver::query()->sole();
    expect($handOver->salary_structure_id)->toBeNull()->and($handOver->offered_variable_pay)->toBeNull();

    $this->travel(1)->minutes();
    ($this->send)('evt-2', 'offer.revised', ['offer' => ['ctc' => '1300000.00', 'variable_pay' => '100000.00', 'salary_template' => 'STANDARD']])->assertStatus(202);
    $handOver->refresh();
    $note = EmployeeTimelineEntry::query()->where('title', 'Offered pay changed in RecruitmentEdge')->sole();

    expect($handOver->salary_structure_id)->toBe($this->structure->id)->and($handOver->offered_ctc)->toBe('1300000.00')->and($handOver->offered_variable_pay)->toBe('100000.00')
        ->and($note->toJson())->not->toContain('1300000')->not->toContain('100000');

    // "0.00" takes the variable pay away again; a repeat of the same offer says nothing new.
    $this->travel(1)->minutes();
    ($this->send)('evt-3', 'offer.revised', ['offer' => ['ctc' => '1300000.00', 'variable_pay' => '0.00', 'salary_template' => 'STANDARD']]);
    ($this->send)('evt-4', 'offer.revised', ['offer' => ['ctc' => '1300000.00', 'variable_pay' => '0.00', 'salary_template' => 'STANDARD']]);
    expect((float) $handOver->refresh()->offered_variable_pay)->toBe(0.0)->and(EmployeeTimelineEntry::query()->where('title', 'Offered pay changed in RecruitmentEdge')->count())->toBe(2);
});
