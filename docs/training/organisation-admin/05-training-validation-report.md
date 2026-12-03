# HumIQ Organisation Administrator: training validation report

**Generated:** 2026-12-02 by `tools/build/registers.js`.
**For:** the people who maintain and review the HumIQ Organisation Administrator training. What was checked, how, and what remains open.

## Deliverable

- `HumIQ-Organisation-Administrator-Complete-Training.pptx`: 1662 slides, 26 modules in 9 learning groups.
- Internal links: 8743 checked, 0 failures (`tools/nav-map/nav-check-OA.json`).
- `HumIQ-Organisation-Administrator-Complete-Training.pdf`: one page per slide, rendered in chunks by tools/build/pdf.py, every internal link of the deck re-added as a PDF link and checked against the deck's link map.
- Build warnings (text fit, layout): 8; each warned slide was rendered and checked by eye.

## Coverage

| Area | Pages/features identified | Pages/features documented | Screenshots | Status |
|---|---:|---:|---:|---|
| M01 Sign in, Home and navigation | 1 | 1 | 1 | Documented |
| M02 My work and approvals | 7 | 7 | 7 | Documented |
| M03 Organisation structure | 39 | 36 | 39 | Partly documented |
| M04 Masters and configuration | 45 | 43 | 45 | Partly documented |
| M05 Users, access and integrations | 25 | 25 | 25 | Documented |
| M06 Workflows and policies | 7 | 7 | 7 | Documented |
| M07 Employees and the employee profile | 11 | 11 | 11 | Documented |
| M08 Joining, changes and letters | 18 | 18 | 18 | Documented |
| M09 Exit and alumni | 7 | 7 | 7 | Documented |
| M10 Attendance and time office | 34 | 34 | 34 | Documented |
| M11 Leave | 9 | 9 | 9 | Documented |
| M12 Compensation and salary structures | 17 | 17 | 17 | Documented |
| M13 Payroll | 21 | 20 | 21 | Partly documented |
| M14 Statutory compliance and tax | 23 | 22 | 23 | Partly documented |
| M15 Expense and travel | 19 | 19 | 19 | Documented |
| M16 Performance | 34 | 34 | 34 | Documented |
| M17 Learning, skills and talent | 36 | 35 | 36 | Partly documented |
| M18 Assets | 9 | 9 | 9 | Documented |
| M19 Workforce planning | 15 | 15 | 15 | Documented |
| M20 Helpdesk, grievances and knowledge | 19 | 19 | 19 | Documented |
| M21 Communication and engagement | 25 | 25 | 25 | Documented |
| M22 Reports and analytics | 12 | 12 | 12 | Documented |
| M23 Audit, change history and data import | 7 | 6 | 7 | Partly documented |
| M24 Daily, monthly and annual routines | 0 | 0 | 0 | Process guidance |
| M25 Troubleshooting | 0 | 0 | 0 | Process guidance |
| M26 Signing out and staying secure | 0 | 0 | 0 | Process guidance |

## Totals

- Rail sections: 9. Navigation modules: 322. Screens inventoried: 440. Forms (new/edit): 104.
- Actions seen on screens (header, toolbar, row): 1354. Workflows/procedures documented: 237.
- Screenshots: 551. Slides: 1662.
- Screens that did not open for the administrator: communication/announcements--edit, services/articles--edit.

## Method

1. Discovery: the application's own navigation and access checks for the organisation administrator (and five other roles for comparison).
2. Capture: every screen opened as the administrator on a disposable training database with the fictional Demo Group; sensitive values masked; interface structure recorded.
3. Research: each module's purpose, fields, actions, rules and calculations taken from the source code and the training data, never invented (see `tools/AGENT-BRIEF.md`).
4. Callouts: element boxes measured on the live screen and drawn as editable PowerPoint shapes.
5. Build and checks: every internal link re-read from the written file. Slides rendered and reviewed by eye: a sample of every layout, every tenth slide, every warned slide, every title longer than 66 characters and the densest calculations. Titles are never cut mid-word (a trailing bracketed remark or clause is dropped first; long titles use smaller type), and calculation rows are sized to their text.

## Known limitations

See `03-module-coverage-and-gap-register.md` (148 items).
