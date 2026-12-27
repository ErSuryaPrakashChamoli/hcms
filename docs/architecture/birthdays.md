# Birthdays and special occasions — wishes, templates, emojis, day notices and the monthly list

For: engineers changing how HumIQ handles birthdays. Extends the person record of Phase 3 (`phase-3-employee-core.md`). Built 2026-10-23; the other occasions, templates and emojis 2026-12-27.

## Special occasions (`People\Services\Occasions`)

| Occasion | Where it comes from | Who sees it |
|---|---|---|
| Birthday, work anniversary, wedding anniversary | The calendar (`Birthdays`, `Anniversaries`) | Colleagues, unless the person keeps it private |
| Promotion, confirmation, new joiner | `EmploymentEvent` / `EmployeeLifecycleChanged` listeners in `ParityServiceProvider` | Colleagues |
| Salary increment | `EmploymentEvent` | The employee only |

**What goes where**

- **E-mail:** the organisation's wish, to the person it is about (`celebration.{kind}.greeting`, with an in-app copy).
- **In-app:** colleagues get one notice per run for everything new in it (`celebration.{kind}.today`), never one per person and never an e-mail. Written wishes reach the person as they are sent; the first emoji on an occasion sends one notice, later ones only add to the count.
- **Salary increment:** no amount, and nothing to colleagues, celebration managers, lists or the wall.

**Rules**

- Celebrated from 06:00 on the tenant's clock on the day the change takes effect, or when it is recorded if that is later. Not celebrated when it took effect more than 90 days earlier (new joiners: 7), so loading history sends nothing.
- `stands()` checks the change again on the day; one undone meanwhile is not celebrated.
- Colleagues can send wishes and one emoji each. Promotions, confirmations and joiners stay open for 7 days (`WISH_DAYS`). Sending the same emoji again takes it back.
- Only the recipient reads the written wishes. Emoji counts show to everyone who may see the occasion.
- Visibility is decided in the services (`Birthdays::visible`, `Occasions::query`), not by the pages.

**Templates:** *Celebrations → Wish templates* (`Pages\WishTemplates`, permission `celebration.manage`): on/off, e-mail on/off, subject, message, whom to tell, who may see it, preview, test e-mail to oneself, back to the default. Stored as `celebration.{group}.*`; the defaults are in `config/humiq.php`.

**Defaults changed on 2026-12-27:** work and wedding anniversaries are on, and the day's notice goes to everyone who may see the occasion. A tenant's own saved settings still win.

**Schema (`2027_03_28_100001_create_occasions`):** `occasions` (unique employee, kind, day), `occasion_reactions` (unique occasion, user), `birthday_wishes.occurrence` (lets someone be congratulated on two promotions in a year). Rolling back deletes the wishes sent on the new occasions.

The sections below describe birthdays.

## What a client can do

- **Record a celebrated birthday** when it differs from the date of birth on official papers (Edit profile and the hire wizard: *Birthday → Celebrated in / On day*; day and month only). Blank means the date of birth. The date of birth itself is never changed.
- **Keep a birthday private** (*Show to colleagues* off): colleagues neither see it nor are reminded; HR still does.
- **Employees** open **Birthdays** (Me): today's birthdays with **Send wishes**, the next two weeks, any month, and the **wishes they received**. **My birthday** lets an employee set their own celebrated day and privacy. Home shows a **Birthdays today** card with one-click **Wish**.
- **HR** (permission `celebration.manage`) sees everyone in their access scope, including private birthdays (marked), downloads a month as CSV, and sets, under **Wish templates** (greeting, whom to tell, who may see) and **Lists for HR** (the lists):
  - colleagues see birthdays of: the whole organisation, the same company, or their team;
  - on the day, tell: nobody, the line manager, the manager + team-mates + direct reports, or everyone who may see it (default);
  - the built-in greeting to the employee (on/off, text with `{name}` and `{organisation}`);
  - the month's list: on/off, and how many days before the month starts (0 = on the 1st);
  - the day's list each morning (on/off), and whether lists and greetings are also emailed.

## Where things are

| Piece | Purpose |
|---|---|
| `People\Models\Person` | `birthday_month`, `birthday_day`, `birthday_shared`; `birthday_key` (month × 100 + day) derived on save from the celebrated birthday, else the date of birth. Invalid days (31 April) are refused; a month without a day clears both. `birthday_key` is kept out of the audit trail (derived). |
| `People\Models\BirthdayWish` | One wish per sender, recipient, year and occasion (unique). Audited without the message (the sender's own words). Access-scoped by the recipient. |
| `People\Services\Birthdays` | Who is celebrated (`on`, `inMonth`, `upcoming`, `countOn`), who may see whom (`query`), `wish`, `wishesFor`, `sendDayNotices`, `sendMonthlyList`, `digestMonthDue`, settings (`celebration.birthdays.*`). |
| `humiq:birthdays:send` (`BirthdayNotices`) | Hourly. Each tenant is handled once its own clock (tenant timezone) passes 06:00; `scheduler_claims` keys `birthdays.day` (per date) and `birthdays.month` (per month) make it once. `--force` resends. |
| Filament | `Pages\Birthdays` (+ `resources/views/filament/pages/birthdays*`), `Support\BirthdayActions::wish` (page and Home), Home side card `home/birthdays.blade.php` (`HomeComposer::birthdays`), `EmployeeForm::birthdayFields`, Employee 360 *Birthday* entry. |

## Rules

- **Day and month only.** Colleagues never see the year or the age. The CSV for HR carries the day, not the date of birth.
- **Today is the tenant's date** (`tenants.timezone`). A 29 February birthday is celebrated on 28 February in other years.
- **Who is celebrated:** employees in Onboarding, Joined, Probation, Confirmed, Active, On leave or Notice period (not pre-joiners, suspended, exited or alumni).
- **Visibility:** `celebration.manage` sees its access scope (`AccessScopes`, applied explicitly so a system run for a recipient is right too). `celebration.view` sees shared birthdays within `celebration.birthdays.visible_to`. A wish is accepted only on the day, never to oneself, once a year, and only for someone the sender can see.
- **Notices** (`Notifier`, events `celebration.birthday.*`, which open the Birthdays page from the notification centre):
  - `celebration.birthday.greeting` to the employee (in-app, + email when `celebration.birthdays.email`);
  - `celebration.birthday.today` to the people around them (in-app; never for private birthdays) and the day's list to celebration managers;
  - `celebration.birthday.month` — the month's list to celebration managers, each list narrowed to the recipient's scope; private birthdays marked;
  - `celebration.birthday.wish` to the recipient (in-app, with the message).
- **Tenant rules and workflows:** the daily run also emits `employee.birthday` (`EmployeeReminderDue`), so a tenant can add its own notification rule (e.g. an email card) or start a workflow. Turn the built-in greeting off if a rule replaces it.
- **Month list timing:** sent when *today + lead days* falls in the first week of a month; a missed run catches up within that week, never later (the page has the list).

## Schema (`2026_11_07_100001_birthdays`)

- `people`: `birthday_month`, `birthday_day`, `birthday_key`, `birthday_shared` (default true); index `(tenant_id, birthday_key)`. The migration fills `birthday_key` from existing dates of birth.
- `birthday_wishes` (tenant-owned): `employee_id`, `sender_user_id`, `sender_employee_id`, `year`, `message`, `read_at`; unique `(employee_id, sender_user_id, year)`. Listed under *people* in `DataInventory`.

## Permissions

`celebration.view` (Employee, Manager, HR Executive, HR Manager, Account Owner) and `celebration.manage` (Tenant HR Admin, HR Manager, Account Owner; Tenant Super Admin through `*`). Run `php artisan humiq:sync-permissions` after deploying, so existing tenants' system roles get them.

## Not done

- Employee import and the API do not carry the celebrated birthday yet (date of birth only).
- Employees with no active HumIQ user get no wish: it is addressed to their user.
