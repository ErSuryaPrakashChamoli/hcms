<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Phase 14: the scheduler heartbeat (read by /health/ready and humiq:readiness).
Schedule::command('humiq:scheduler:heartbeat')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('humiq:configuration:publish-due')->dailyAt('00:05')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:workflows:tick')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('humiq:lifecycle:reminders')->dailyAt('06:00')->withoutOverlapping()->onOneServer();
// Birthdays: hourly, so each tenant is greeted after 06:00 on its own clock (claimed once per day and once per month).
Schedule::command('humiq:birthdays:send')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('humiq:performance:reminders')->dailyAt('07:00')->withoutOverlapping()->onOneServer();
// HROne setup parity HP-8b: scheduled goal check-in prompts, each tenant at its own hour (claimed once per day).
Schedule::command('humiq:performance:check-in-prompts')->hourly()->withoutOverlapping()->onOneServer();
// HROne setup parity HP-8h / HP-8i: 360 rounds (close passed windows, automatic launch) and periodic reviews (open / missed).
Schedule::command('humiq:performance:feedback-rounds')->dailyAt('06:40')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:performance:periodic-reviews')->dailyAt('06:45')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:attendance:process')->dailyAt('02:00')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:leave:accrue')->dailyAt('01:00')->withoutOverlapping()->onOneServer();
// HROne parity HP-1: unused comp-off lapses after its validity (first in, first out; once per claim).
Schedule::command('humiq:leave:expire-comp-off')->dailyAt('01:15')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:attendance:absence-alerts')->dailyAt('07:30')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:attendance:device-alerts')->hourly()->withoutOverlapping()->onOneServer();
// 2026-12-22: EasyTime Pro punches into attendance (does nothing until EasyTime is switched on for an organisation).
Schedule::command('humiq:attendance:easytime-sync')->everyFiveMinutes()->withoutOverlapping(20)->onOneServer();
Schedule::command('humiq:lifecycle:confirmation-reviews')->dailyAt('06:15')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:lifecycle:retirement-due')->dailyAt('06:20')->withoutOverlapping()->onOneServer();
// Fixed-term contracts: HR and the line manager are told a contract ends within employee.contract.expiry_alert_days (once per end date).
Schedule::command('humiq:contracts:expiry-alerts')->dailyAt('06:30')->withoutOverlapping()->onOneServer();
// HROne setup parity 08.2: onboarding checklists and induction programmes that start N days before joining.
Schedule::command('humiq:onboarding:start-due')->dailyAt('06:25')->withoutOverlapping()->onOneServer();
// HROne setup parity AS-A: reminders for assets whose sub type needs the employee's acknowledgement.
Schedule::command('humiq:assets:acknowledgement-reminders')->dailyAt('08:30')->withoutOverlapping()->onOneServer();
// HROne setup parity EX-C: unreported expenses past the tenant's expense expiry period expire.
Schedule::command('humiq:expense:expire')->dailyAt('01:25')->withoutOverlapping()->onOneServer();
// HROne setup parity (Security → Disable login): the daily catch-up of the lifecycle-state sign-in rule.
Schedule::command('humiq:security:login-status')->dailyAt('00:40')->withoutOverlapping()->onOneServer();
// HROne parity SV-7: the nightly catch-up of role membership rules (only the grants the rules made themselves).
Schedule::command('humiq:access:role-rules')->dailyAt('00:45')->withoutOverlapping()->onOneServer();
// HROne setup parity P4 (Inbox → Archive inbox): automatic archiving of Approval Center items waiting too long.
Schedule::command('humiq:inbox:archive')->dailyAt('01:30')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:compliance:sync')->weeklyOn(1, '00:30')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:learning:tick')->dailyAt('03:00')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:learning:send-reminders')->dailyAt('07:30')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:talent:send-reminders')->dailyAt('07:45')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:workforce:send-reminders')->dailyAt('08:00')->withoutOverlapping()->onOneServer();
// Phase 11: scheduled compensation changes become effective on their date (each change locked, made effective once).
Schedule::command('humiq:compensation:effect')->dailyAt('00:20')->withoutOverlapping()->onOneServer();
// Owner, 2026-12-28: salaries approved in recruitment that could not be assigned when the person joined.
Schedule::command('humiq:recruitment:assign-salaries')->dailyAt('00:25')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:compensation:send-reminders')->dailyAt('08:15')->withoutOverlapping()->onOneServer();
// HROne setup parity BP-9: reminders to claim reimbursements, and managers asked for planned variable pay.
Schedule::command('humiq:payroll:claim-reminders')->dailyAt('08:40')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:payroll:variable-pay-tasks')->dailyAt('08:45')->withoutOverlapping()->onOneServer();
// HROne parity PO-4: open payroll runs recalculated in the background on payroll.auto_calculate_day (0 = never, the default).
Schedule::command('humiq:payroll:auto-calculate')->dailyAt('05:15')->withoutOverlapping()->onOneServer();
// HROne setup parity HP-9d: reward points credited per the reward points policies (cycle credits, lapses, expiry; off by default).
Schedule::command('humiq:engage:credit-points')->dailyAt('01:30')->withoutOverlapping()->onOneServer();
// Phase 12: SLA warnings / escalations, reminders, auto-close, catalogue promotion (idempotent reminder log).
Schedule::command('humiq:service-desk:process')->hourly()->withoutOverlapping()->onOneServer();
// Phase 13: surveys open / close on their dates, invitations and reminders (idempotent log), campaigns; announcements publish and deliver.
Schedule::command('humiq:engagement:process')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('humiq:communication:process')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('humiq:exit:tick')->dailyAt('04:00')->withoutOverlapping()->onOneServer();
// HROne parity WO-13: letter schedules due today, transfer letters on the effective date, expired bulk letter downloads.
Schedule::command('humiq:letters:tick')->dailyAt('06:50')->withoutOverlapping()->onOneServer();
// Documents and letters — e-signature: signing requests past their expiry become expired.
Schedule::command('humiq:letters:esign-expire')->hourlyAt(10)->withoutOverlapping()->onOneServer();
Schedule::command('humiq:reports:run-due')->hourly()->withoutOverlapping()->onOneServer();
// Phase 14: inbound integration events (the queue applies them at once; this run picks up retries and expired leases).
Schedule::command('humiq:integrations:process')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('humiq:webhooks:deliver')->everyMinute()->withoutOverlapping()->onOneServer();
// Calls whose browsers all went away without saying so.
Schedule::command('humiq:chat:tidy')->everyMinute()->withoutOverlapping()->onOneServer();
// SaaS.8: notification deliveries stuck in sending (worker lost) or left queued (job lost).
Schedule::command('humiq:notifications:recover')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('humiq:retention:purge')->dailyAt('03:30')->withoutOverlapping()->onOneServer();
// Documents governance: employee documents' retention rules per document type (acts only where documents.retention.enabled).
Schedule::command('humiq:documents:retention')->dailyAt('03:35')->withoutOverlapping()->onOneServer();
// SaaS.8: the audit chains are verified daily and the result recorded (it was never scheduled); queue tables pruned.
Schedule::command('humiq:audit:verify --scheduled')->dailyAt('02:30')->withoutOverlapping()->onOneServer();
// HCM programme M6: each audit chain's head written outside the database, after the night's verification.
Schedule::command('humiq:audit:anchor')->dailyAt('03:10')->withoutOverlapping()->onOneServer();
// HCM programme (operations): the nightly database dump, only where the operators turned it on (HUMIQ_BACKUP_SCHEDULED).
Schedule::command('humiq:backup --scheduled')->dailyAt('01:30')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:operations:prune')->dailyAt('03:45')->withoutOverlapping()->onOneServer();
// Operability: new, spiking and recurring errors alert platform operators (in-app, e-mail, optional webhook).
Schedule::command('humiq:errors:alert')->everyMinute()->withoutOverlapping()->onOneServer();
// SaaS.9: export recovery and expiry, due tenant deletions (deletions only when HUMIQ_TENANT_DELETION_ENABLED).
Schedule::command('humiq:offboarding:tick')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
// SaaS.10: self-service signup applications (expiry, provisioning, retries, activation).
Schedule::command('humiq:signups:tick')->everyMinute()->withoutOverlapping()->onOneServer();
// SaaS.6: commercial expiries the dates already decided (idempotent; effective the day after each end, however late).
Schedule::command('humiq:subscriptions:settle')->dailyAt('00:15')->withoutOverlapping()->onOneServer();
Schedule::command('humiq:billing:provider-events')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
// SaaS.7 completion: billing periods and draft invoices (after the subscription settlement); off unless enabled (no price exists until B-4).
Schedule::command('humiq:billing:run')->dailyAt('00:45')->withoutOverlapping()->onOneServer()->when(fn () => (bool) config('humiq.billing.run_enabled'));
Schedule::command('humiq:warehouse:export')->dailyAt('05:00')->withoutOverlapping()->onOneServer();
// 2026-12-02: the demo organisation (deploy.sh --demo) back to its starting data every night, so what visitors changed is
// gone by morning; does nothing on a server without one (humiq.demo.nightly_reset: on in production unless set).
Schedule::command('humiq:demo:reset --force')->dailyAt((string) config('humiq.demo.reset_at', '03:00'))->timezone((string) config('humiq.demo.reset_timezone', 'Asia/Kolkata'))
    ->withoutOverlapping(120)->onOneServer()->when(fn () => (bool) config('humiq.demo.nightly_reset'));
