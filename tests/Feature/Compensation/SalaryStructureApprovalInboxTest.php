<?php

use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\ApprovalDecisions;
use App\Domain\Experience\Services\WorkInbox;
use App\Domain\Identity\Models\User;

/* A salary structure version sent for approval waits in My work (and the Approval Center) for another approver. */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    // The preparer may approve too, but never their own version.
    $this->preparer = tenantUser($this->tenant, ['compensation.configure', 'compensation.approve']);
    $this->approver = tenantUser($this->tenant, ['compensation.approve']);
    $structures = app(CompensationStructures::class);
    $standard = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();
    $this->version = $structures->submit($structures->newVersion($standard, $this->preparer, '2026-11-01'), $this->preparer);
});

/** The approval items of a kind waiting for the user (a fresh read). */
function structureApprovals(User $user)
{
    app()->forgetInstance(ApprovalCenter::class);

    return collect(app(ApprovalCenter::class)->pending($user))->where('type', 'salary_structure')->values();
}

/** Every row of the user's My work inbox, by key. */
function inboxKeys(User $user, string $section = 'all'): array
{
    app()->forgetInstance(ApprovalCenter::class);
    $inbox = app(WorkInbox::class)->for($user);
    $rows = $section === 'all' ? collect($inbox)->except('completed')->flatten(1) : $inbox[$section];

    return collect($rows)->pluck('key')->all();
}

it('lists the version for another approver only, and its preparer sees it waiting on others', function () {
    $id = 'salary_structure:'.$this->version->id;
    $item = structureApprovals($this->approver)->sole();

    expect($item->id)->toBe($id)
        ->and($item->title)->toBe('Standard structure · version '.$this->version->version)
        ->and($item->requestedBy)->toBe($this->preparer->name)
        ->and($item->can('approve'))->toBeTrue()->and($item->can('reject'))->toBeTrue()
        ->and(inboxKeys($this->approver))->toContain($id)
        ->and(app(WorkInbox::class)->attentionCount($this->approver))->toBeGreaterThanOrEqual(1)
        ->and(ApprovalCenter::kinds())->toMatchArray(['salary_structure' => 'Salary structure']);

    // Never the preparer's own, never someone without approval rights.
    expect(structureApprovals($this->preparer))->toBeEmpty()
        ->and(structureApprovals(tenantUser($this->tenant, ['compensation.configure'])))->toBeEmpty()
        ->and(inboxKeys($this->preparer, 'waiting'))->toContain('mine-structure:'.$this->version->id);
});

it('approves the version from the inbox, which then leaves both lists', function () {
    $id = 'salary_structure:'.$this->version->id;
    structureApprovals($this->approver);

    expect(app(ApprovalDecisions::class)->decide($this->approver, $id, 'approve', 'Checked'))->toBe('Salary structure approved');

    $version = $this->version->refresh();
    expect($version->status)->toBe('scheduled')->and($version->approved_by)->toBe($this->approver->id)
        ->and(structureApprovals($this->approver))->toBeEmpty()
        ->and(inboxKeys($this->preparer, 'waiting'))->not->toContain('mine-structure:'.$version->id);
});

it('approves a later version from the inbox, superseding the approved one loaded without its structure', function () {
    // Production, 2026-12-10: approving "version 3" from the inbox stopped with "Attempted to lazy load [structure]" — the
    // approved version it closes is read without its structure, and its audit label read the structure lazily.
    $structures = app(CompensationStructures::class);
    $structures->approve($this->version, $this->approver);
    $this->travelTo('2026-12-10 17:00:00');
    expect($structures->promoteDue())->toBe(1); // the scheduler also saves the version without its structure loaded
    $next = $structures->submit($structures->newVersion($this->version->structure, $this->preparer, '2026-12-02'), $this->preparer);
    $id = 'salary_structure:'.$next->id;

    expect(structureApprovals($this->approver)->firstWhere('id', $id)->riskReason)->toBe('Start date already passed')
        ->and(app(ApprovalDecisions::class)->decide($this->approver, $id, 'approve', 'ok'))->toBe('Salary structure approved')
        ->and($next->refresh()->status)->toBe('active')
        ->and($this->version->refresh())->status->toBe('superseded')->effective_to->toDateString()->toBe('2026-12-01');
});

it('returns the version to draft from the inbox, only with a note', function () {
    $id = 'salary_structure:'.$this->version->id;
    structureApprovals($this->approver);

    expect(fn () => app(ApprovalDecisions::class)->decide($this->approver, $id, 'reject', ''))->toThrow(InvalidArgumentException::class);
    expect($this->version->refresh()->status)->toBe('pending_approval');

    structureApprovals($this->approver);
    expect(app(ApprovalDecisions::class)->decide($this->approver, $id, 'reject', 'HRA should be 40%'))->toBe('Returned to draft');
    expect(SalaryStructureVersion::query()->findOrFail($this->version->id))->status->toBe('draft')->decision_note->toBe('HRA should be 40%')
        ->and(structureApprovals($this->approver))->toBeEmpty();
});
