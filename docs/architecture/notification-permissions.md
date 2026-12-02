# Notification rules and templates: who may do what (F18)

Date: 2 December 2026. **For:** engineers.

## Who may do what

| Role | View | Create | Edit | Delete |
|---|---|---|---|---|
| Platform operator | Yes | Yes | Yes | Yes |
| Tenant Super Admin | Yes | Yes | Yes | Yes |
| Tenant HR Admin | Yes | Yes | Yes | Yes |
| HR Manager | Yes | – | – | – |
| HR Executive | Only if given `notification.view` separately | – | – | – |
| Employee | – | – | – | – |
| Account Owner, Auditor (unchanged) | Yes | – | – | – |

Keys: `notification.view`, `notification.create`, `notification.update`, `notification.delete`. Existing organisations get
the two new keys from `humiq:sync-permissions` (part of `db:seed --force` on deploy): Super Admin and HR Admin only. A custom
role that could edit gets nothing new.

## Where it is enforced

1. **Policy:** `NotificationPolicy` (one key per ability).
2. **Service:** `NotificationSetup` checks the person's own permission again. Every screen goes through it.
3. **Models:** `NotificationUse` protects what is in use, on every path.
4. **Screens:** `NotificationSetupActions` (New, Edit, Delete). Deleting asks for a reason.
5. **Copies:** copying a template needs `notification.create` (`create_permission` in `config/humiq.php`).
6. **API:** none reaches rules or templates. A test fails if one is added.

Every create, change and delete is on the audit trail with the person, the before and after values, and the reason.

## What "in use" means

- **A rule** is in use while it is switched on and a live workflow raises its event. A workflow is live while it is switched
  on with a published version, or while one of its runs is in flight. Every workflow raises the `workflow.…` events; its
  own start event counts too.
- **A template** is in use while any rule sends it.

| Change | While in use |
|---|---|
| Delete the rule | Refused |
| Move the rule to another event | Refused |
| Switch the rule off | Allowed with a reason (a wrong notice must be stoppable at once; it can be switched on again) |
| Delete the template | Refused |
| Switch off a template of a rule in use | Allowed with a reason |

Refusals give counts, never workflow names: the person may not be allowed to see workflows.

Tests: `tests/Feature/Notifications/NotificationSetupPermissionsTest.php`.
