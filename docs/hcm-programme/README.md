# HumIQ HCM programme — December 2026

Product ownership and architecture programme started 2026-12-14: a repository-backed audit of HumIQ, three employee
intake channels on one foundation (manual, bulk, recruitment system), a formal hand-over from RecruitmentEdge (RMS), and
a prioritised roadmap for the rest of the product. RMS stays a separate product; nothing here needs a change in the RMS
repository (the RMS side of contract 1.1 was later built in RecruitmentEdge's own repository; see
[../go-live/HUMIQ_INTEGRATION_STATUS.md](../go-live/HUMIQ_INTEGRATION_STATUS.md)).

Branch `feature/dec_14_feature` (from `01dcdd7e`). Nothing is merged or deployed. The consolidated go-live set (the
second prompt of 2026-12-14: modules A–O, hardening, go-live readiness) is in [../go-live/](../go-live/) and supersedes
the roadmap (4), capability matrix (3) and test report (12) below for release decisions.

| # | Document | Status |
|---|---|---|
| 1 | [Architecture overview](01-architecture-overview.md) | done |
| 2 | [Current-state audit](02-current-state-audit.md) | done |
| 3 | [Capability matrix](03-capability-matrix.md) | done |
| 4 | [Prioritised roadmap](04-roadmap.md) | history; plan of record is [HUMIQ_MASTER_ROADMAP](../go-live/HUMIQ_MASTER_ROADMAP.md) |
| 5 | [Domain architecture](05-domain-architecture.md) | done |
| 6 | [Employee intake architecture](../architecture/employee-intake.md) | done |
| 7 | [Manual and bulk intake specification](07-manual-and-bulk-intake.md) | done |
| 8 | [RMS integration architecture](../architecture/rms-integration.md) (§11 for this programme) | done |
| 9 | [Hand-over API contract](../api/rms-handover-contract.md) + generated [connection kit](../api/rms-connection-kit.md) | done |
| 10 | [Document transfer specification](10-document-transfer.md) | done |
| 11 | [Security and permission model](11-security-and-permissions.md) | done |
| 12 | [Test and acceptance report](12-test-and-acceptance-report.md) | intake programme; whole-product results in [HUMIQ_TEST_REPORT](../go-live/HUMIQ_TEST_REPORT.md) |
| 13 | [Known limitations](13-known-limitations.md) | done |
| 14 | [Deployment and operations requirements](14-deployment-and-operations.md) | done |
| — | [Decision log](decision-log.md) | decisions taken without the owner, each reversible |
