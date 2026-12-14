# 13. Known limitations (2026-12-14)

## Intake and RMS

| # | Limitation | Effect | Plan |
|---|---|---|---|
| L1 | RecruitmentEdge does not send `candidate.handed_over` yet | Connections that use the hand-over trigger create no joiner until RMS builds it; such connections should keep "on acceptance" until then | RMS team, contract 1.1 §10 |
| L2 | Existing receivers are not subscribed to the three new acknowledgement events | RMS hears about refusals and holds only through the status endpoint until HR ticks the events on the receiver | By design (decision log D4) |
| L3 | Pre-boarding joiners have no sign-in before day one | Joiners cannot fill their own details or tasks in HumIQ; HR or RMS does | Owner decision WRK-7 |
| L4 | The joining approval is requested by HR from Employee 360; nothing starts it automatically | A joiner waits until HR requests it | Could start on hand-over in M4 |
| L5 | Who in RMS approved a hand-over is not sent | HumIQ's audit shows the hand-over time and reference, not the RMS approver | Optional field in a later contract version |
| L6 | A joining confirmed on another day than planned moves the probation end and the hire's own position and reporting rows, but not rows HR changed since (more than one open row, a closed row) | Those rows keep the planned day; HR corrects them on the 360 | By design (same rule as changing the expected date) |
| L7 | The hand-over dataset has no parked-reason breakdown (reasons live on the inbound events) | Hold reasons are counted on the connection page, not in reports | Later M4 |
| L8 | Readiness on the Upcoming joiners list is computed per row on the visible page | Fine for normal pages; slower with hundreds of joiners per page | Memoised per request |

## Product-wide (from the audit)

See [02-current-state-audit.md](02-current-state-audit.md) and [03-capability-matrix.md](03-capability-matrix.md):
half-day holidays, hourly leave, monthly-only payroll, draft statutory packs, no error tracking, unkeyed audit chain
(the four M3 security findings are fixed). API keys issued before M3 keep their scopes; review them on Integrations → API
keys. Sign-in ends at the daily 04:00 run after the last working day, not at midnight. Scheduled reports owned by
someone who cannot export (for example the built-in Executive role) now fail with the reason; give the owner
`analytics.export` or let an exporter own the report.

## Verification limits

- Tests run on SQLite in memory; MySQL / MariaDB-specific behaviour (locks, JSON, strict mode) of the new code was not
  run against a real server.
- The RMS side of contract 1.1 is specified, not exercised end to end (RMS has not built it).
