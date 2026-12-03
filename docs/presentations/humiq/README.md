# Markedge HumIQ training library

**For:** Markedge trainers, implementation specialists and platform operators who deliver HumIQ training, and
maintainers who rebuild the decks. First built on 21 October 2026 (branch `feature/oct_20_humiq_phase_1`, commit
`72c96a73`). **Updated on 1 December 2026:** every screenshot was recaptured from the running application after the
product was renamed PeopleOS → HumIQ (branch `production` at `bc02a603` plus that day's working tree), on a freshly
seeded disposable database, and the slide text was rewritten to match the new screens. No application code or
configuration was changed.

HumIQ is **not yet generally available**: the release gate is NO-GO (10 of 14 gates blocked, 1 failing,
re-verified 2 December 2026; see `docs/saas/SaaS-Final-Release-Gate.md`). Every deck says so. None of the training work changes a gate.

## At a glance (1 December 2026)

| Deck | Slides | Screenshots used | Size |
|---|---|---|---|
| 01-HumIQ-Employee-User-Training.pptx | 72 | 73 | 7.0 MB |
| 02-HumIQ-Manager-Self-Service-Training.pptx | 38 | 34 | 4.1 MB |
| 03-HumIQ-HR-Administrator-Training.pptx | 135 | 154 | 16.7 MB |
| 04-HumIQ-Client-Onboarding-and-Implementation-Playbook.pptx | 131 | 102 | 10.3 MB |
| 05-HumIQ-Platform-Administrator-Training.pptx | 42 | 35 | 3.6 MB |
| 06-Markedge-Internal-HumIQ-Operations.pptx | 25 | 18 | 2.3 MB |
| 07-HumIQ-Troubleshooting-and-Support-Playbook.pptx | 49 | 26 | 2.9 MB |
| 08-HumIQ-Security-Governance-and-Compliance.pptx | 43 | 34 | 3.8 MB |
| 09-HumIQ-Executive-and-Client-Demo.pptx | 31 | 25 | 3.3 MB |
| 10-HumIQ-HCM-System-Architecture-and-Workflows.pptx | 43 | 10 | 1.4 MB |
| 11-HumIQ-Implementation-UAT-and-Go-Live-Checklist.pptx | 46 | 21 | 3.1 MB |
| 12-HumIQ-Reporting-and-Analytics-Training.pptx | 38 | 29 | 3.3 MB |

- **693 slides**; every slide has speaker notes; all 12 files pass the pptx validator and open in PowerPoint-compatible tools.
  No built deck contains the old name: the footer wordmark is drawn as "Hum" + "IQ".
- **444 genuine screenshots** in `screenshots/`, all recaptured on 1 December 2026 (unannotated originals; pictures no
  deck uses were removed), each listed in `SCREENSHOT-INVENTORY.md` with its deck, role, workflow, action, result,
  status and prerequisite.
- **85 workflows** in `FEATURE-TO-PRESENTATION-MATRIX.md`; all but one process stage have screenshot evidence in a deck.
- **Two review passes** of every slide at the first build, and a text update against the recaptured pictures on
  1 December 2026; results in `QA-REPORT.md`.

## The decks

| # | File | For | What it teaches |
|---|---|---|---|
| 01 | `01-HumIQ-Employee-User-Training.pptx` | Every employee | Sign in, Home, profile, leave, attendance, requests, pay and tax, goals, learning, communication |
| 02 | `02-HumIQ-Manager-Self-Service-Training.pptx` | Line managers | Team visibility, approvals, team attendance, goals and one-on-ones, team insights, access limits |
| 03 | `03-HumIQ-HR-Administrator-Training.pptx` | HR administrators and HR managers | People records, hiring, lifecycle, documents, time and leave, payroll and statutory, growth, compensation, letters, requests, exit, imports, audit |
| 04 | `04-HumIQ-Client-Onboarding-and-Implementation-Playbook.pptx` | Markedge implementation team, customer project team | 28 implementation stages from kickoff to handover, on a tenant provisioned and configured from empty |
| 05 | `05-HumIQ-Platform-Administrator-Training.pptx` | Markedge platform operators | Operator sign-in with MFA, tenant lifecycle, commercial pages in shadow mode, operations, audit, readiness, offboarding |
| 06 | `06-Markedge-Internal-HumIQ-Operations.pptx` | Markedge internal HR and operations | Markedge as its own employer on an ordinary tenant, separate from SaaS operations |
| 07 | `07-HumIQ-Troubleshooting-and-Support-Playbook.pptx` | Support staff | Real error, validation, restricted and blocked states, with diagnosis and escalation |
| 08 | `08-HumIQ-Security-Governance-and-Compliance.pptx` | Security, compliance and governance reviewers | Roles, scope, field protection, audit, MFA, separation of duties, export, retention, holds, deletion |
| 09 | `09-HumIQ-Executive-and-Client-Demo.pptx` | Customer executives | Outcomes and the product on real screens, with live versus not-yet-available stated |
| 10 | `10-HumIQ-HCM-System-Architecture-and-Workflows.pptx` | Architects and engineers | Layers, tenancy, access, effective dating, audit, workflows, payroll safeguards, integration boundaries |
| 11 | `11-HumIQ-Implementation-UAT-and-Go-Live-Checklist.pptx` | Customer UAT lead, implementation team | Environment, data, configuration and role testing, UAT cases with reference runs, defects, go-live criteria |
| 12 | `12-HumIQ-Reporting-and-Analytics-Training.pptx` | HR analysts, executives, auditors | Dashboards, analytics pages, reports and export, audit and operational reports, known gaps |

## The navigable design system (used by the Organisation Administrator training)

The complete training for a client's organisation administrator lives in `docs/training/organisation-admin/` and is
built with the navigable design system kept here: `tools/build/design.js` (brand values from the application and the
module colours), `tools/build/modular.js` (navigation bar with Contents/Home, module chip, submodule, progress and
Previous/Next; footer; clickable contents, module and summary slides; links resolved from stable slide keys) and
`tools/build/check-nav.js` (re-reads a built deck and checks every internal link, the chrome bands and the footers).
The 12 decks above do not use it and are unchanged.

## Supporting documents

| File | Purpose |
|---|---|
| `README.md` | This page |
| `WORKFLOW-INVENTORY.md` | Phase B: every workflow mapped to its real screen, before capture |
| `SCREENSHOT-INVENTORY.md` | Every screenshot: deck, user and role, workflow, screen, action, expected result, environment, status, prerequisite (generated) |
| `FEATURE-TO-PRESENTATION-MATRIX.md` | Each feature or workflow, its status label, its evidence and the decks that teach it |
| `HUMIQ-PRESENTATION-ACCURACY-REGISTER.md` | Material claims in the decks with their evidence source and status |
| `QA-REPORT.md` | Rendering, integrity and coverage checks of the final decks |
| `supporting/HumIQ-Customer-Implementation-Checklist.xlsx` (+ `.md`) | One row per implementation stage, with status drop-downs |
| `supporting/HumIQ-Go-Live-Handover-Checklist.xlsx` (+ `.md`) | Items to complete before support takes over |
| `supporting/HumIQ-UAT-Test-Cases.xlsx` (+ `.md`) | UAT cases with the reference run observed in the training environment; Pass/Fail left for the customer |
| `screenshots/<role>/*.png` | Original, unannotated screenshots |

## Feature-status labels

Every screenshot slide shows one of these labels, and the matrix and register use the same seven:
VERIFIED IN RUNNING APPLICATION · IMPLEMENTED BUT NOT VERIFIED END-TO-END · AVAILABLE ONLY AFTER CONFIGURATION ·
DISABLED BY SAFETY OR COMMERCIAL GATES · INCOMPLETE · NOT IMPLEMENTED · UNABLE TO VERIFY.

## How the screenshots were produced

- **Environment (1 December 2026 recapture):** a disposable SQLite database, `hcm_training_showcase`, migrated and
  freshly seeded with `UxShowcaseSeeder` (fictional people at the fictional Demo Group; the seeder refuses any database
  not named `*_showcase` and refuses production), served by one local PHP server on port 8098 with environment
  variables only. The development database `hcm` and the development server on port 8000 were not used. (The first
  build, 21 October 2026, used a MySQL database of the same name served on ports 8098–8101.)
- **What changed in the product since the first build:** most forms are step wizards with a Review step; the Employee
  360 has Profile, Time and Activity views instead of Records; payroll has a guided Run payroll page; employee import
  works end to end (a per-organisation switch the platform operator turns on); Northwind Retail is set up in Karnataka /
  Bengaluru. Defects F8, F25, F38 and the Balances name search are fixed. On 2 December 2026 F44 (report grouping) and
  the document self-verify server error were fixed too (the uploader now sees Verify switched off, with the reason); the
  affected pictures were re-captured with `tools/capture/98-fixes.mjs`.
- **Execution:** workflows were really executed on that database: leave requested, approved and rejected; attendance
  corrected and processed; people hired and imported; managers changed; documents verified; letters issued; exits
  completed; and two fictional customer tenants provisioned by the platform operator and configured from empty. Each
  state shown happened.
- **Accounts:** the showcase personas use the seeder's public fixture password, which works on `*_showcase` databases
  only. The tenant super admin and the platform operator use a per-run password kept outside the repository. The operator
  is enrolled in MFA through the real set-up screen, and the authenticator key is kept outside the repository.
- **Nothing else switched on:** public signup, live payments and tenant deletion stayed off; no security setting was
  weakened. The only switch turned on was employee import for Demo Group, by the operator with a reason.
- **No secrets on screen:** the operator's QR code and key were covered before capture; recovery codes, tokens,
  invitation and reset links were never captured.
- **Annotations:** the PNG files are unannotated. Numbered callouts in the decks are editable PowerPoint shapes drawn
  from element boxes recorded at capture time (`tools/manifests/*.json`).

## Rebuild

Requirements: Node.js 22, the repository's own Playwright Chromium (`npx playwright install chromium` at the repository
root), Python 3 with Pillow (contact sheets), and LibreOffice (the snap build) for rendering checks.

```bash
cd docs/presentations/humiq/tools
npm ci                                   # pptxgenjs, sharp, exceljs (separate from the application)

# 1. A disposable database (never a real tenant), then serve it on its own port
mysql -e "CREATE DATABASE hcm_training_showcase"
DB_DATABASE=hcm_training_showcase php artisan migrate --force
DB_DATABASE=hcm_training_showcase HUMIQ_SEED_PASSWORD=<private value> php artisan db:seed --class=UxShowcaseSeeder --force
# serve from public/ with: DB_DATABASE=hcm_training_showcase CACHE_STORE=array MAIL_MAILER=log LOG_CHANNEL=stderr php -S 127.0.0.1:8098 ../../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php

# 2. Capture (scripts in order; 00 enrols the operator's authenticator)
export TRAINING_BASE_URL=http://127.0.0.1:8098 TRAINING_SEED_PASSWORD_FILE=<file holding the seed password>
node capture/00-operator-mfa.mjs && node capture/10-leave-flow.mjs && node capture/20-attendance-flow.mjs   # then 30-…99-, and 98-recapture last

# 3. Build
node build/build-all.js          # all decks (or: node build/build-all.js 04 07)
node build/supporting.js         # checklists and UAT workbook
node build/inventory.js          # SCREENSHOT-INVENTORY.md
node build/matrix.js             # FEATURE-TO-PRESENTATION-MATRIX.md
python3 build/check.py           # integrity check (python-pptx), then node build/qa-report.js
```

The 1 December 2026 recapture used a SQLite file instead of MySQL (\`DB_CONNECTION=sqlite\`,
\`DB_DATABASE=<path>/hcm_training_showcase\`, with \`APP_CONFIG_CACHE\` / \`APP_ROUTES_CACHE\` pointed at non-existent files so
a cached configuration cannot redirect the run to the development database) and a single server
(\`PHP_CLI_SERVER_WORKERS=1\`: SQLite refuses concurrent writers). After a recapture, rebuild, then remove pictures no deck
references any more, so the screenshot folder holds only current captures.

Capture scripts change data on purpose, so run them once, in order, on a fresh database. The scripts that executed
workflows in parallel (`30-…99-`) were written for four servers sharing one database; rerunning a single script on an
already-used database may find records in a different state.

## Maintenance

- When a defect named in the decks is fixed (F18 notification rules, F45 executive datasets, F46 scheduled starter
  reports and others in `docs/reports/documentation-gaps.md`), re-capture the affected flow, change the slide's status
  label, and update the accuracy register and the matrix. F8, F25, F38 and the Balances name search were fixed and the
  decks updated on 1 December 2026; F44 and the document self-verify error on 2 December 2026.
- Capture scripts record callout boxes in `tools/manifests/*.json` when a script finishes. The pictures whose boxes had
  gone stale (`client-onboarding/90-onb-34`, `61`–`65`, `82`, `83`, `internal-operations/96-int-01`, `02`) were
  re-captured on 2 December 2026 by `tools/capture/98-fixes.mjs`, which runs last and supersedes
  `90-onboarding-z-forms.mjs` for them. Its step-1 form pictures show a live "Available" code check, so on a database
  that already holds those records run them against a copy of the snapshot made before them (`SNAPSHOT=…`, see the
  script header).
- When a release gate changes, update `tools/build/decks/common.js` (`statusDetailed`, `RELEASE_LINE` in `build/lib.js`)
  and rebuild every deck.
- Contact details, prices, hosting region and service levels are not stated anywhere in the repository; the decks say
  "to be confirmed with the SaaS provider" rather than inventing them.
