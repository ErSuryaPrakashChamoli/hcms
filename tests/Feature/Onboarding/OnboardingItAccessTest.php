<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Identity\Models\Role;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Onboarding\Models\OnboardingPlan;
use App\Domain\Onboarding\Models\OnboardingTask;
use App\Domain\Onboarding\Models\OnboardingTemplate;
use App\Domain\Onboarding\Models\OnboardingTemplateItem;
use App\Domain\Onboarding\Services\Onboarding;
use App\Domain\Onboarding\Support\ItAccess;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\TaskInbox;
use App\Filament\Resources\OnboardingTemplates\Pages\EditOnboardingTemplate;
use App\Filament\Resources\OnboardingTemplates\RelationManagers\ItemsRelationManager;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/* Onboarding IT access: an onboarding item for accounts, e-mail and system access, assigned to the IT role, due relative
   to joining, completed system by system with who and when recorded — and never a credential. */

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->onboarding = app(Onboarding::class);
    $this->itRole = Role::query()->where('slug', 'asset-admin')->firstOrFail();
    $this->it = tenantUser($this->tenant, [], ['name' => 'Ira IT']);
    $this->it->roles()->attach($this->itRole);
    $this->outsider = tenantUser($this->tenant, ['onboarding.act']);
    $this->employee = employeeWithUser();
    $this->template = OnboardingTemplate::create(['name' => 'Joiners', 'key' => 'joiners', 'priority' => 1]);
});

it('reads the configured systems and keeps an item\'s own list clean', function () {
    app(SettingsRepository::class)->set('onboarding.it_access.systems', "E-mail\n VPN , Chat\ne-mail\n\n", 'test');
    expect(ItAccess::catalogue())->toBe(['E-mail', 'VPN', 'Chat']);

    $item = $this->template->items()->create(['phase' => 'preboarding', 'type' => 'it_access', 'title' => 'Accounts', 'owner_type' => 'employee', 'it_systems' => ['VPN', ' VPN', 'E-mail', '']]);
    $task = $this->template->items()->create(['phase' => 'day_one', 'type' => 'task', 'title' => 'Desk', 'owner_type' => 'employee', 'it_systems' => ['VPN']]);
    expect($item->refresh()->it_systems)->toBe(['VPN', 'E-mail'])->and($task->refresh()->it_systems)->toBeNull()
        ->and(config('humiq.onboarding.item_types'))->toHaveKey('it_access');
});

it('assigns IT access to the IT role, due relative to joining, and completes it system by system with who and when', function () {
    $this->template->items()->create(['phase' => 'preboarding', 'type' => 'it_access', 'title' => 'Set up accounts', 'owner_type' => 'employee', 'due_offset_days' => -2, 'it_systems' => ['E-mail', 'VPN']]);
    $plan = $this->onboarding->start($this->employee, $this->template);
    $task = $plan->tasks()->sole();

    expect($task->type)->toBe('it_access')
        ->and($task->owner_role_id)->toBe($this->itRole->id)->and($task->owner_user_id)->toBeNull()
        ->and($task->due_on->toDateString())->toBe('2024-12-30')
        ->and(ItAccess::pending($task->it_access))->toBe(['E-mail', 'VPN'])
        ->and(NotificationDelivery::query()->where('user_id', $this->it->id)->where('event', 'onboarding.task.assigned')->exists())->toBeTrue();

    expect(fn () => $this->onboarding->complete($task, 'done', null, $this->it))->toThrow(RuntimeException::class, 'each system first')
        ->and(fn () => $this->onboarding->recordItAccess($task, ['E-mail'], $this->outsider))->toThrow(RuntimeException::class, 'not assigned to you')
        ->and(fn () => $this->onboarding->recordItAccess($task, ['Payroll'], $this->it))->toThrow(RuntimeException::class, 'Choose the systems');

    $this->travelTo('2026-12-20 10:00:00');
    $partial = $this->onboarding->recordItAccess($task, ['E-mail'], $this->it);
    expect($partial->status)->toBe('pending')->and(ItAccess::pending($partial->it_access))->toBe(['VPN'])
        ->and(ItAccess::progress($partial->it_access))->toBe('1 of 2 systems')
        ->and(collect($partial->it_access)->firstWhere('system', 'E-mail'))->toMatchArray(['given_by' => $this->it->id]);

    $done = $this->onboarding->recordItAccess($task->refresh(), ['VPN', 'E-mail'], $this->it);
    expect($done->status)->toBe('completed')->and($done->completed_by)->toBe($this->it->id)->and($done->note)->toBeNull()
        ->and(collect($done->it_access)->pluck('given_by')->unique()->all())->toBe([$this->it->id])
        ->and(collect($done->it_access)->firstWhere('system', 'E-mail')['given_at'])->toStartWith('2026-12-20')
        ->and(array_keys($done->it_access[0]))->toBe(['system', 'given_by', 'given_at'])
        ->and(ItAccess::summary($done->it_access))->toContain('E-mail: given by Ira IT')
        ->and($plan->refresh()->status)->toBe('completed');

    $audit = AuditEvent::query()->where('entity_type', OnboardingPlan::class)->where('entity_id', $plan->id)->where('reason', 'IT access given')->orderBy('id')->get();
    expect($audit)->toHaveCount(2)
        ->and($audit->flatMap(fn (AuditEvent $e) => $e->fieldChanges()->pluck('field'))->all())->toBe(['IT access: E-mail', 'IT access: VPN'])
        ->and(fn () => $this->onboarding->recordItAccess($done, ['VPN'], $this->it))->toThrow(RuntimeException::class, 'already closed');
});

it('keeps the item\'s own role or user when it names one', function () {
    $hrRole = Role::query()->where('slug', 'hr-executive')->firstOrFail();
    $this->template->items()->create(['phase' => 'day_one', 'type' => 'it_access', 'title' => 'HRMS access', 'owner_type' => 'role', 'owner_role_id' => $hrRole->id, 'it_systems' => ['HRMS']]);
    $this->template->items()->create(['phase' => 'day_one', 'type' => 'it_access', 'title' => 'Laptop login', 'owner_type' => 'user', 'owner_user_id' => $this->hr->id, 'it_systems' => ['Laptop']]);
    $tasks = $this->onboarding->start($this->employee, $this->template)->tasks()->orderBy('id')->get();

    expect($tasks->pluck('owner_role_id')->all())->toBe([$hrRole->id, null])
        ->and($tasks->pluck('owner_user_id')->all())->toBe([null, $this->hr->id]);
});

it('lets IT record access from the onboarding inbox without asking for anything else', function () {
    Filament::getPanel('admin')->boot();
    $this->template->items()->create(['phase' => 'day_one', 'type' => 'it_access', 'title' => 'Set up accounts', 'owner_type' => 'employee', 'it_systems' => ['E-mail', 'Chat']]);
    $task = $this->onboarding->start($this->employee, $this->template)->tasks()->sole();
    Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $this->template, 'pageClass' => EditOnboardingTemplate::class])
        ->assertOk()->assertSee('IT access')->assertSee('E-mail, Chat')->assertSee('IT role');

    $this->actingAs($this->it);
    Livewire::test(TaskInbox::class)->call('setTab', 'onboarding')
        ->assertCanSeeTableRecords([$task])
        ->assertTableActionHidden('complete', $task)
        ->callTableAction('itAccess', $task, ['systems' => ['E-mail', 'Chat']])
        ->assertHasNoTableActionErrors()
        ->assertNotified('IT access given');

    expect(OnboardingTask::query()->find($task->id))->status->toBe('completed')->note->toBeNull();
    expect(OnboardingTemplateItem::query()->where('type', 'it_access')->value('it_systems'))->toBe(['E-mail', 'Chat']);
});
