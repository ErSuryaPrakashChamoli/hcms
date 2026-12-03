<?php

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Configuration\Cloning\CloneRegistry;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\PermissionRegistry;
use App\Domain\Notifications\Exceptions\NotificationInUseException;
use App\Domain\Notifications\Models\NotificationRule;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Domain\Notifications\Services\NotificationSetup;
use App\Domain\Notifications\Support\NotificationUse;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Filament\Resources\NotificationRules\NotificationRuleResource;
use App\Filament\Resources\NotificationRules\Pages\ManageNotificationRules;
use App\Filament\Resources\NotificationTemplates\NotificationTemplateResource;
use App\Filament\Resources\NotificationTemplates\Pages\ManageNotificationTemplates;
use App\Filament\Support\AuditReasonField;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
| F18 (2026-12-02): who may view, create, edit and delete notification rules and templates (least privilege), enforced by
| the policy, the service and the screens; every change on the audit trail; rules and templates in use protected.
*/

const NOTIFICATION_KEYS = ['notification.view', 'notification.create', 'notification.update', 'notification.delete'];

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
});

/** A user of the tenant who holds one of its system roles. */
function userWithRole(Tenant $tenant, string $slug): User
{
    return app(TenantContext::class)->runAs($tenant, function () use ($tenant, $slug) {
        $user = tenantUser($tenant);
        $user->roles()->attach(Role::query()->where('slug', $slug)->sole());

        return $user->fresh();
    });
}

function notificationTemplate(array $attributes = []): NotificationTemplate
{
    return NotificationTemplate::create($attributes + ['key' => 't_'.uniqid(), 'name' => 'Leave asked', 'subject' => 'Leave', 'body' => 'Leave was asked for.']);
}

function notificationRule(array $attributes = []): NotificationRule
{
    return NotificationRule::create($attributes + [
        'name' => 'Tell HR about leave', 'event' => 'leave.requested', 'audience' => [['type' => 'manager']], 'channels' => ['in_app'],
        'notification_template_id' => ($attributes['notification_template_id'] ?? null) ?: notificationTemplate()->id, 'status' => 'active',
    ]);
}

/** A published workflow on the event. */
function liveWorkflow(string $event = 'leave.requested', array $attributes = []): Workflow
{
    [$nodes, $edges] = linear([]);

    return publishWorkflow($nodes, $edges, ['name' => 'Leave approval', 'trigger_event' => $event] + $attributes);
}

// ---- who may do what ---------------------------------------------------------------------------------------------------

it('gives each role exactly the agreed keys', function () {
    $held = fn (string $slug) => Role::query()->where('slug', $slug)->sole()->permissions->pluck('key')->intersect(NOTIFICATION_KEYS)->sort()->values()->all();
    $all = collect(NOTIFICATION_KEYS)->sort()->values()->all();

    expect($held('tenant-super-admin'))->toBe($all)
        ->and($held('tenant-hr-admin'))->toBe($all)
        ->and($held('hr-manager'))->toBe(['notification.view'])
        ->and($held('hr-executive'))->toBe([])
        ->and($held('employee'))->toBe([]);

    // Nobody else may create, edit or delete.
    $may = Role::query()->where('is_system', true)->whereHas('permissions', fn ($q) => $q->whereIn('key', ['notification.create', 'notification.update', 'notification.delete']))->orderBy('slug')->pluck('slug')->all();
    expect($may)->toBe(['tenant-hr-admin', 'tenant-super-admin']);
});

it('lets each role do only its own things, in the policy and in the service', function (string $slug, array $abilities) {
    $record = notificationRule();
    $template = $record->template;
    $user = $slug === 'platform-admin' ? platformAdmin() : userWithRole($this->tenant, $slug);
    $gate = Gate::forUser($user);
    $can = [];
    foreach ([['viewAny', NotificationRule::class, NotificationTemplate::class], ['view', $record, $template], ['create', NotificationRule::class, NotificationTemplate::class], ['update', $record, $template], ['delete', $record, $template]] as [$ability, $rule, $tpl]) {
        expect($gate->allows($ability, $rule))->toBe($gate->allows($ability, $tpl));
        $can[$ability] = $gate->allows($ability, $rule);
    }
    expect(array_keys(array_filter($can)))->toBe($abilities);

    $setup = app(NotificationSetup::class);
    $attempts = [
        'create' => fn () => $setup->create(NotificationTemplate::class, ['key' => 'new_'.uniqid(), 'name' => 'New', 'subject' => 's', 'body' => 'b'], $user),
        'update' => fn () => $setup->update($record, ['name' => 'Renamed'], $user, 'Test'),
        'delete' => fn () => $setup->delete($record, $user, 'Test'),
    ];
    foreach ($attempts as $ability => $attempt) {
        in_array($ability, $abilities, true) ? $attempt() : expect($attempt)->toThrow(AuthorizationException::class);
    }
    expect(NotificationRule::query()->whereKey($record->id)->exists())->toBe(! in_array('delete', $abilities, true));
})->with([
    'platform admin' => ['platform-admin', ['viewAny', 'view', 'create', 'update', 'delete']],
    'tenant super admin' => ['tenant-super-admin', ['viewAny', 'view', 'create', 'update', 'delete']],
    'tenant HR admin' => ['tenant-hr-admin', ['viewAny', 'view', 'create', 'update', 'delete']],
    'HR manager' => ['hr-manager', ['viewAny', 'view']],
    'HR executive' => ['hr-executive', []],
    'employee' => ['employee', []],
]);

it('lets an HR executive view once that is given separately, and nothing more', function () {
    $executive = userWithRole($this->tenant, 'hr-executive');
    $extra = Role::factory()->create();
    $extra->permissions()->sync(app(PermissionRegistry::class)->idsMatching(['notification.view']));
    $executive->roles()->attach($extra);
    $gate = Gate::forUser($executive->fresh());

    expect($gate->allows('viewAny', NotificationRule::class))->toBeTrue()
        ->and($gate->allows('create', NotificationRule::class))->toBeFalse()
        ->and($gate->allows('update', notificationRule()))->toBeFalse()
        ->and($gate->allows('delete', notificationRule()))->toBeFalse();
});

it('gives an existing organisation\'s Super Admin and HR Admin the new keys on deploy, and no custom role', function () {
    // As before this release: the keys did not exist; a custom role could edit.
    $new = Permission::query()->whereIn('key', ['notification.create', 'notification.delete'])->pluck('id');
    foreach (Role::query()->where('is_system', true)->get() as $role) {
        $role->permissions()->detach($new);
        $role->forceFill(['template_keys' => array_values(array_diff($role->template_keys ?? [], ['notification.create', 'notification.delete']))])->save();
    }
    $custom = Role::factory()->create(['slug' => 'notices-desk', 'is_system' => false]);
    $custom->permissions()->sync(app(PermissionRegistry::class)->idsMatching(['notification.view', 'notification.update']));

    $this->artisan('humiq:sync-permissions')->assertSuccessful();
    actAsTenant($this->tenant);

    $holders = Role::query()->whereHas('permissions', fn ($q) => $q->whereIn('key', ['notification.create', 'notification.delete']))->orderBy('slug')->pluck('slug')->all();
    expect($holders)->toBe(['tenant-hr-admin', 'tenant-super-admin']);
});

// ---- the screens -------------------------------------------------------------------------------------------------------

it('shows New, Edit and Delete to an HR Admin, and only the list to an HR Manager', function () {
    $rule = notificationRule();
    $pages = [[ManageNotificationRules::class, $rule], [ManageNotificationTemplates::class, $rule->template]];

    foreach ($pages as [$page, $record]) {
        $this->actingAs(userWithRole($this->tenant, 'tenant-hr-admin'));
        Livewire::test($page)->assertSee($record->name)->assertActionVisible('create')
            ->assertActionVisible(TestAction::make('edit')->table($record))->assertActionVisible(TestAction::make('delete')->table($record));

        $this->actingAs(userWithRole($this->tenant, 'hr-manager'));
        Livewire::test($page)->assertSee($record->name)->assertActionHidden('create')
            ->assertActionHidden(TestAction::make('edit')->table($record))->assertActionHidden(TestAction::make('delete')->table($record));
    }
});

it('opens neither screen to an HR Executive or an employee', function (string $slug) {
    $this->actingAs(userWithRole($this->tenant, $slug));
    $this->get(NotificationRuleResource::getUrl('index'))->assertForbidden();
    $this->get(NotificationTemplateResource::getUrl('index'))->assertForbidden();
})->with(['hr-executive', 'employee']);

it('refuses an action a browser calls by name without the permission', function () {
    $rule = notificationRule();
    $this->actingAs(userWithRole($this->tenant, 'hr-manager'));

    foreach (['edit' => ['name' => 'Taken over'], 'delete' => [AuditReasonField::NAME => 'Gone']] as $action => $data) {
        Livewire::test(ManageNotificationRules::class)
            ->call('mountAction', $action, [], ['table' => true, 'recordKey' => (string) $rule->id])
            ->set('mountedActions.0.data', $data)
            ->call('callMountedAction');
    }
    Livewire::test(ManageNotificationTemplates::class)->call('mountAction', 'create')
        ->set('mountedActions.0.data', ['name' => 'Mine', 'key' => 'mine', 'subject' => 's', 'body' => 'b', 'status' => 'active'])->call('callMountedAction');

    expect($rule->fresh()?->name)->toBe('Tell HR about leave')
        ->and(NotificationTemplate::query()->where('key', 'mine')->exists())->toBeFalse();

    // The same call by someone who may delete does delete, so the refusal above is the permission's.
    $this->actingAs(userWithRole($this->tenant, 'tenant-hr-admin'));
    Livewire::test(ManageNotificationRules::class)
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $rule->id])
        ->set('mountedActions.0.data', [AuditReasonField::NAME => 'Gone'])
        ->call('callMountedAction');
    expect(NotificationRule::query()->whereKey($rule->id)->exists())->toBeFalse();
});

it('creates, edits and deletes through the screens, with every change and its reason on the audit trail', function () {
    $admin = userWithRole($this->tenant, 'tenant-hr-admin');
    $this->actingAs($admin);
    Livewire::test(ManageNotificationTemplates::class)
        ->callAction('create', ['name' => 'Joined', 'key' => 'joined', 'subject' => 'Welcome', 'body' => 'Hello', 'status' => 'active'])->assertHasNoActionErrors();
    $template = NotificationTemplate::query()->where('key', 'joined')->sole();

    Livewire::test(ManageNotificationRules::class)
        ->callAction('create', ['name' => 'Welcome', 'event' => 'employee.joined', 'notification_template_id' => $template->id, 'status' => 'active', 'audience' => [['type' => 'subject']], 'channels' => ['in_app'], 'conditions' => []])->assertHasNoActionErrors();
    $rule = NotificationRule::query()->where('name', 'Welcome')->sole();
    expect($rule->tenant_id)->toBe($this->tenant->id)->and($template->tenant_id)->toBe($this->tenant->id);

    Livewire::test(ManageNotificationRules::class)
        ->callAction(TestAction::make('edit')->table($rule), ['name' => 'Welcome everyone', AuditReasonField::NAME => 'Clearer name'])->assertHasNoActionErrors();

    // A reason is asked for before anything is deleted.
    Livewire::test(ManageNotificationRules::class)
        ->callAction(TestAction::make('delete')->table($rule), [AuditReasonField::NAME => ''])->assertHasActionErrors([AuditReasonField::NAME => 'required']);
    expect($rule->fresh())->not->toBeNull();
    Livewire::test(ManageNotificationRules::class)
        ->callAction(TestAction::make('delete')->table($rule), [AuditReasonField::NAME => 'No longer used'])->assertHasNoActionErrors();
    Livewire::test(ManageNotificationTemplates::class)
        ->callAction(TestAction::make('delete')->table($template), [AuditReasonField::NAME => 'Its rule is gone'])->assertHasNoActionErrors();
    expect(NotificationRule::query()->whereKey($rule->id)->exists())->toBeFalse()
        ->and(NotificationTemplate::query()->whereKey($template->id)->exists())->toBeFalse();

    $trail = AuditEvent::query()->where('module', 'notifications')->orderBy('id')->get();
    $seen = $trail->map(fn (AuditEvent $e) => [class_basename($e->entity_type), $e->action, $e->reason, $e->actor_id])->all();
    expect($seen)->toBe([
        ['NotificationTemplate', AuditAction::Create, null, $admin->id],
        ['NotificationRule', AuditAction::Create, null, $admin->id],
        ['NotificationRule', AuditAction::Update, 'Clearer name', $admin->id],
        ['NotificationRule', AuditAction::Delete, 'No longer used', $admin->id],
        ['NotificationTemplate', AuditAction::Delete, 'Its rule is gone', $admin->id],
    ]);
});

// ---- rules and templates in use ----------------------------------------------------------------------------------------

it('never deletes a rule a live workflow depends on, on any path', function (string $event) {
    liveWorkflow();
    $rule = notificationRule(['event' => $event]);
    $admin = userWithRole($this->tenant, 'tenant-super-admin');

    expect(app(NotificationUse::class)->workflowsUsing($rule))->toHaveCount(1)
        ->and(fn () => $rule->delete())->toThrow(NotificationInUseException::class, 'a workflow in use, so it cannot be deleted')
        ->and(fn () => app(NotificationSetup::class)->delete($rule, $admin, 'Test'))->toThrow(NotificationInUseException::class)
        ->and(fn () => app(NotificationSetup::class)->delete($rule, platformAdmin(), 'Test'))->toThrow(NotificationInUseException::class);

    // On screen: the window says why and has no delete button; a browser that sends the delete anyway gets a notice.
    $this->actingAs($admin);
    Livewire::test(ManageNotificationRules::class)
        ->mountAction(TestAction::make('delete')->table($rule))->assertMountedActionModalSee('In use: Tell HR about leave')->assertMountedActionModalSee('Switch it off first')
        ->call('callMountedAction')->assertNotified('Not deleted');
    expect($rule->fresh())->not->toBeNull();
})->with(['its trigger' => 'leave.requested', 'a workflow step' => 'workflow.task.assigned']);

it('protects a rule while a run is in flight, even when the workflow is switched off', function () {
    $workflow = liveWorkflow();
    $run = WorkflowInstance::create(['workflow_id' => $workflow->id, 'workflow_version_id' => $workflow->published->id, 'status' => InstanceStatus::Waiting, 'context' => [], 'started_at' => now()]);
    $workflow->update(['status' => ActiveStatus::Inactive]);
    $rule = notificationRule();
    expect(fn () => $rule->delete())->toThrow(NotificationInUseException::class);

    $run->update(['status' => InstanceStatus::Completed]);
    $rule->delete();
    expect(NotificationRule::query()->whereKey($rule->id)->exists())->toBeFalse();
});

it('keeps the event of a rule in use and switches it off only with a reason; then it can be deleted', function () {
    liveWorkflow();
    $rule = notificationRule();
    $admin = userWithRole($this->tenant, 'tenant-hr-admin');
    $setup = app(NotificationSetup::class);

    expect(fn () => $setup->update($rule->fresh(), ['event' => 'leave.approved'], $admin, 'Test'))->toThrow(NotificationInUseException::class, 'its event cannot be changed')
        ->and(fn () => $setup->update($rule->fresh(), ['status' => 'inactive'], $admin))->toThrow(NotificationInUseException::class, 'Give a reason');

    // On screen the same refusal is a notice and nothing is saved.
    $this->actingAs($admin);
    Livewire::test(ManageNotificationRules::class)->callAction(TestAction::make('edit')->table($rule), ['status' => 'inactive'])->assertNotified('Not saved');
    expect($rule->fresh()->status)->toBe(ActiveStatus::Active);

    // Other edits stay free; switching off with a reason works and is on the trail; then the rule can go.
    $setup->update($rule->fresh(), ['name' => 'Tell the manager'], $admin);
    $setup->update($rule->fresh(), ['status' => 'inactive'], $admin, 'It told the wrong people');
    expect(AuditEvent::query()->where('entity_id', $rule->id)->where('entity_type', NotificationRule::class)->latest('id')->value('reason'))->toBe('It told the wrong people');
    $setup->delete($rule->fresh(), $admin, 'Replaced');
    expect(NotificationRule::query()->whereKey($rule->id)->exists())->toBeFalse();
});

it('leaves rules alone that no live workflow depends on', function () {
    liveWorkflow('exit.resignation_submitted');
    liveWorkflow('leave.requested', ['key' => 'off', 'name' => 'Off'])->update(['status' => ActiveStatus::Inactive]);
    Workflow::create(['name' => 'Never published', 'key' => 'draft', 'trigger_event' => 'leave.requested']);
    $rule = notificationRule();
    expect(app(NotificationUse::class)->ruleDeletionRefusal($rule))->toBeNull();

    // Another organisation's workflow never counts.
    $other = provisionTenant('Other');
    app(TenantContext::class)->runAs($other, fn () => liveWorkflow());
    actAsTenant($this->tenant);
    expect(app(NotificationUse::class)->ruleDeletionRefusal($rule))->toBeNull();
    $rule->delete();
});

it('never deletes a template a rule sends, and asks for a reason before switching it off', function () {
    liveWorkflow();
    $rule = notificationRule();
    $template = $rule->template;
    $admin = userWithRole($this->tenant, 'tenant-hr-admin');

    expect(fn () => $template->delete())->toThrow(NotificationInUseException::class, 'sent by 1 notification rule')
        ->and(fn () => app(NotificationSetup::class)->update($template->fresh(), ['status' => 'inactive'], $admin))->toThrow(NotificationInUseException::class, 'Give a reason');
    $this->actingAs($admin);
    Livewire::test(ManageNotificationTemplates::class)
        ->mountAction(TestAction::make('delete')->table($template))->assertMountedActionModalSee('In use: Leave asked')
        ->call('callMountedAction')->assertNotified('Not deleted');

    app(NotificationSetup::class)->update($template->fresh(), ['status' => 'inactive'], $admin, 'Being rewritten');
    expect($template->fresh()->status)->toBe(ActiveStatus::Inactive);
});

// ---- other organisations, copies and the API -----------------------------------------------------------------------------

it('never reaches another organisation\'s rules', function () {
    $other = provisionTenant('Other');
    $theirs = app(TenantContext::class)->runAs($other, fn () => notificationRule(['name' => 'Their rule']));
    actAsTenant($this->tenant);
    $admin = userWithRole($this->tenant, 'tenant-super-admin');
    $this->actingAs($admin);

    expect(NotificationRule::query()->whereKey($theirs->id)->exists())->toBeFalse();
    Livewire::test(ManageNotificationRules::class)->assertDontSee('Their rule')
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $theirs->id])
        ->set('mountedActions.0.data', [AuditReasonField::NAME => 'Gone'])->call('callMountedAction');
    expect(app(TenantContext::class)->runAs($other, fn () => NotificationRule::query()->whereKey($theirs->id)->exists()))->toBeTrue();
});

it('asks for the create permission to copy a template', function () {
    expect(app(CloneRegistry::class)->for('notification_template')->createPermission())->toBe('notification.create');
});

it('has no API that writes or lists notification rules or templates', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => preg_match('#notification[-_]?(rule|template)#i', $r->uri().' '.$r->getActionName()));
    $outside = $routes->reject(fn ($r) => str_starts_with($r->uri(), 'admin/notification-'))->map(fn ($r) => $r->uri())->values()->all();
    expect($outside)->toBe([])
        ->and($routes->flatMap(fn ($r) => $r->methods())->unique()->diff(['GET', 'HEAD'])->values()->all())->toBe([]);
});
