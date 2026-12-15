# 13. Known limitations (2026-12-14)

## Intake and RMS

| # | Limitation | Effect | Plan |
|---|---|---|---|
| L1 | RecruitmentEdge does not send `candidate.handed_over` yet | Connections that use the hand-over trigger create no joiner until RMS builds it; such connections should keep "on acceptance" until then | RMS team, contract 1.1 §10 |
| L2 | Existing receivers are not subscribed to the three new acknowledgement events | RMS hears about refusals and holds only through the status endpoint until HR ticks the events on the receiver | By design (decision log D4) |
| L3 | ~~Pre-boarding joiners have no sign-in before day one~~ | **Resolved 2026-12-14**: limited pre-boarding sign-in (D21, `tests/Feature/Intake/PreboardingAccessTest.php`) | — |
| L4 | ~~The joining approval is requested by HR from Employee 360; nothing starts it automatically~~ | **Resolved 2026-12-14**: Setup → Before joining → Start joining approval "When the joiner is added" (D24, `tests/Feature/Intake/JoiningApprovalStartTest.php`) | — |
| L5 | Who in RMS approved a hand-over is not sent | HumIQ's audit shows the hand-over time and reference, not the RMS approver | Optional field in a later contract version |
| L6 | A joining confirmed on another day than planned moves the probation end and the hire's own position and reporting rows, but not rows HR changed since (more than one open row, a closed row) | Those rows keep the planned day; HR corrects them on the 360 | By design (same rule as changing the expected date) |
| L7 | The hand-over dataset has no parked-reason breakdown (reasons live on the inbound events) | Hold reasons are counted on the connection page, not in reports | Later M4 |
| L8 | Readiness on the Upcoming joiners list is computed per row on the visible page | Fine for normal pages; slower with hundreds of joiners per page | Memoised per request |

## Product-wide (from the audit)

The product-wide list is now [docs/go-live/HUMIQ_KNOWN_LIMITATIONS.md](../go-live/HUMIQ_KNOWN_LIMITATIONS.md). Of the
audit's gaps, half-day holidays, hourly leave, error tracking and the unkeyed audit chain were built on 2026-12-14;
monthly-only payroll (D27) and unverified statutory packs remain. API keys issued before M3 keep their scopes; review them on Integrations → API
keys. Sign-in ends at the daily 04:00 run after the last working day, not at midnight. Scheduled reports owned by
someone who cannot export (for example the built-in Executive role) now fail with the reason; give the owner
`analytics.export` or let an exporter own the report.

## Verification limits

- Feature tests run on SQLite in memory; the MySQL concurrency suite and the migration replay ran on MySQL 8.4
  (results in [docs/go-live/HUMIQ_TEST_REPORT.md](../go-live/HUMIQ_TEST_REPORT.md)); MariaDB was not run.
- The RMS side of contract 1.1: see [docs/go-live/HUMIQ_INTEGRATION_STATUS.md](../go-live/HUMIQ_INTEGRATION_STATUS.md).
