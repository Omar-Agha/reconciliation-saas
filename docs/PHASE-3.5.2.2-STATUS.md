# Phase 3.5.2.2 status

## Baseline and authorization

2026-12-06. Backend checkpoint complete and ready for architectural review. Phase 3.5.2.1 had completed verification in the working tree. Recorded its authorized files as a separate local commit on main, 9f29e33e141eb6d53fa8eb3086c239193952dc16, and used that commit as the starting checkpoint. The 335-test, 2,723-assertion run and upgrade fingerprints are recorded in the [previous status](PHASE-3.5.2.1-STATUS.md). The inherited diff for AGENTS.md and the Horizon and bootstrap providers still hashes to bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646.

| Unit                                  | Implementation                                                                                                 | Verification                                                                                                      |
| ------------------------------------- | -------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| Baseline and boundaries               | Reviewed existing tenancy locks, parse/validation leases, cleanup and evidence readers.                        | Migrated the committed baseline in a disposable PostgreSQL 18.7 database and inspected evidence FKs and triggers. |
| Durable request and structural guards | Added typed batch request fields, the scoped base FK, legal transition guards and deferred lease/audit checks. | Fresh and populated PostgreSQL 18.7 migrations, lifecycle constraints, atomic rollback and guarded down passed.   |
| Admission, worker and recovery        | Added scoped admission and recovery actions, pinned worker parsing, and capability reporting.                  | Independent PostgreSQL races, the deferred lease check, and Horizon termination at staging and promotion passed.  |
| Historical reads and financial replay | Added safe reprocessing status and retained revision-qualified previews.                                       | The workbook oracle, incompatible mapping test, and populated-upgrade fingerprints passed.                        |
| Deployment and final checks           | Recorded the write fence, worker-first admission, release probe, and compatible rollback requirements.         | Full regression passed 351 tests and 2,860 assertions. Focused, static and frontend checks passed.                |

## PostgreSQL dependencies

- The batch workflow and structure guards currently prohibit Parsing with a publication and reject pointer changes. A legal successor must be created under the batch lock and attached in the same commit, with the original retained.
- Source row and publication retention key off the immutable scoped publication, independently of the current pointer. Prepared and Transactions pin the current confirmed evidence and retain the restrictive batch composite references.
- Admission and recovery use the organization, source, and batch lock order. The worker claims the exact batch work revision and stages only that partition. The organization lock also serializes mapping, validation, confirmation, archive, and membership mutations.

## Durable request and authorization

The migration adds nine nullable typed columns to the batch. They store the UUID request key, base publication and observed workflow revisions, current operation revision, pinned parser version and JSONB profile, requesting actor and time, and the empty-row-policy reason. Parsing, Failed and Cancelled give the retained request its lifecycle state. A scoped FK binds the base to the canonical batch and a trigger verifies its exact lifecycle and immutable intent. Completion and return to mapping clear the fields after recording their audit. A partial audit index deduplicates admission and completion per scoped request UUID.

| Operation                  | Actor and source                                                                                    | Lifecycle                                                                                                                                                                                                                                    |
| -------------------------- | --------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| New request                | Verified current Owner or Admin with ImportFinancialRecords. Active source. Admission flag enabled. | V1 Awaiting Mapping, or v1 Failed after the exact current validation recorded a validation limit or infrastructure failure. Requires confirmation and both expected revisions.                                                               |
| Retry or return to mapping | Verified current Owner or Admin with ImportFinancialRecords. Active source.                         | Retained Failed or Cancelled request. Requires confirmation, request UUID and exact workflow revision. Retry reuses the original intent and advances the operation revision. Return keeps the old publication and requires fresh validation. |
| Cancel reprocessing        | Verified current Owner or Admin with ImportFinancialRecords. Active and archived sources.           | Retained active request. Requires confirmation, request UUID and exact workflow revision.                                                                                                                                                    |
| Admitted worker            | Organization-scoped job with exact work revision and live token.                                    | Continues after source archival or membership revocation.                                                                                                                                                                                    |
| Inspect evidence           | Existing financial viewer or evidence download policy, as applicable.                               | Status exposes the base and pending version independently. Preview exposes only the current or explicitly validation-pinned publication.                                                                                                     |

The admission service checks membership and verified email under the organization lock and then locks the source and batch. Structural constraints protect workflow validity, the original and request identity, immutable publications and historical rows. The confirmation and normalization FKs plus the Prepared freeze exclude normalized evidence from the admission states. Stage writes use the exact claim under the batch lock. Each committed replacement chunk queues a deferred wall-clock check on the batch. Promotion also queues a deferred wall-clock check and requires its matching completion audit.

## Interfaces for Phase 3.5.2.3

- ManageImportReprocessing.start accepts source and batch IDs, exact current publication and workflow revisions, a request UUID, the enumerated reason, and explicit confirmation.
- ManageImportReprocessing.retry, cancel and resumeMapping accept the source and batch IDs, request UUID, expected workflow revision and explicit confirmation.
- ImportReprocessingQuery.find returns safe scoped status with base revision, target version, exact workflow and work revisions, and categorical failure. ImportPreviewQuery.source continues to expose current or validation-pinned published rows to permitted members.
- Existing mapping, validation, preparation and normalization actions retain their separate admission rules. Keep the 680 ms normalization page-write p95 against the 250 ms target and all inherited release gates open.

## Deployment and rollback

1. Rehearse on an isolated copy. Apply the migration during an ingestion write fence with admission disabled. PostgreSQL takes an Access Exclusive lock on import_batches for the nullable fields and validated checks and locks referenced tables for FKs. The partial audit index scans audit_events and conflicts with writes during its build. This checkpoint performs no historical data backfill. Measure table scans, locks, and index build time at deployed volume.
2. Keep INGESTION_REPROCESSING_ENABLED=false. Deploy the history-aware worker release and set INGESTION_WORKER_RELEASE to its immutable release identifier. Gracefully recycle Horizon and verify actual worker processes on each ingestion queue group. Run ingestion:parser-capabilities --worker and match probe IDs, worker PIDs, loaded release and parser versions in protected logs. Repeat across worker processes. Local CLI output verifies only the local process.
3. Exercise first publication and an isolated replacement. Resume the scheduler and ordinary ingestion after verification. Enable backend admission only after all serving workers support versions 1 and 2. The earlier stale worker recorded parse_unsupported for pinned v2 before reading the workbook. That old release cannot emit the new parse_version_unavailable code. Upgraded workers emit it only for positively unavailable pinned versions.
4. For rollback after a replacement exists, disable new admission and keep the schema and all referenced parser and evaluator implementations. Use a build that supports the persisted requests, repeated publications, and exact evidence pins. Drain or recover admitted work with a compatible worker. Schema rollback refuses retained requests, unavailable-version evidence, multiple publications, and recorded reprocessing history outside the guarded test database.

## Verification evidence

### Migration and replay

- Applied fresh migrations on PostgreSQL 18.7 and applied the additive migration to a populated Phase 3.5.2.1 clone in 22.44 ms on the small fixture. Three v1/v2 publications and six validations remained intact, including two Invalid and four Passed outcomes, earlier validation revisions, two Prepared batches, and two published normalization executions and transactions. The unpublished import acquired no request.
- Before-and-after publication digests matched at 83505af230bf965e0b92577a29de238b. Batch, source row, validation, diagnostic, audit, execution, transaction and observation digests matched. Exact Prepared replay and normalization input SHA-256 values matched for both versions at c0af47127f576c95ad0cee89b6417ec1c35ee860816d6e90125665f6335f3939 and dacf9df607d6a565f442c6405eea8471928c5865449a04368266e4045cc9200b.
- An injected index-name collision aborted the migration after the column DDL started. The isolated clone retained the original schema. The rehearsal times describe the synthetic fixture.

### Financial oracle

- Parsed the synthetic A1:D6 workbook under v1, retained five rows at positions 2–6, and got required date, amount and currency errors at position 6.
- Reprocessed the same import and original bytes under v2. The historical validation still points to all five original row IDs and its original diagnostic positions. The new current publication contains positions 2–5 and records position 6 as skipped. Duplicate upload still opens the same canonical import.
- A fresh Passed validation became the confirmed Prepared pin for the replacement. Normalization completed four materialized rows using the unchanged financial evaluator. The synthetic workbook uses supported amounts. The original workbook’s USD 10.123 excess-precision behavior remains covered by the inherited financial policy.
- A separate styled trailing row that changed the published width from five to four invalidated the old saved mapping signature.

### Concurrency and worker recovery

- Independent PostgreSQL connections contended on the organization lock for duplicate admissions and races against validation, confirmation, mapping writes, cancellation, source archival and membership revocation. Duplicate admission produced one work revision and one admission audit. Active reprocessing blocked new mapping and validation work. Tests exercised source and tenant scope, cancellation after staging, retained retry intent, expired lease at commit, and rollback after completion audit failure.
- Isolated Redis and Horizon probes identified the loaded release and parser versions on an actual worker. Terminated a worker after a committed staging chunk, and another after the pointer update but before completion audit and commit. Independent readers saw only the base publication in both cases. Restarted Horizon and redispatched due work under the expired PostgreSQL claim. Each case converged on one replacement and one completion audit.
- A v1-only worker running the new failure taxonomy recorded parse_version_unavailable while retaining the v1 publication. Restoring a capable worker and retrying the same request completed the replacement. An unknown pinned version also failed closed.
- The unmodified Phase 3.5.2.1 worker attempted the same scheduled operation against the upgraded schema using the v1 batch mirrors. PostgreSQL rejected its replacement. The capable build recovered that retained work revision, preserved the historical validation and original SHA-256, and completed the four-row oracle with committed evidence.
- The empty migration rolled back and reapplied in isolation. After four successful replacements, the rollback guard refused schema removal. The eight publications and four completion audit records remained present.

## Modified files

- The additive migration changes batch workflow guards, scoped reprocessing references, immutable publication promotion and deferred commit checks.
- Ingestion changes cover application admission and recovery, parse leases and jobs, parser profile support, the lifecycle model and safe status query, existing validation and mapping gates, and historical preview. Worker capability probes use the existing Artisan and Horizon infrastructure. Audit adds scoped reprocessing events.
- Added the focused reprocessing PostgreSQL tests, synthetic workbook fixture and independent admission process. Updated the Ingestion translation catalog, operating notes, design record and decision log.

## Final checks

### Application actions, publication constraints, and parser and evaluator replay

33 focused tests and 242 assertions passed. The suite exercised request scope, legal states, immutable history, formatted blanks, stale leases, retry and the exact evaluator and replay fixtures.

### Prepared and Transactions integration

64 tests and 772 assertions passed. The committed workbook oracle also verified that a fresh Passed validation and exact replacement pin materialized four transactions.

### Full PostgreSQL regression

351 tests and 2,860 assertions passed on reconciliation_test with Xdebug disabled and a 512 MiB PHP CLI limit. Fresh test setup exercised the full migration sequence.

### Static, formatting and frontend

Serial Larastan, isolated-candidate Pint, Vue typecheck, Vite build, Blade compilation, Arabic translation catalog parsing and git diff --check passed.

### Preservation and review boundary

Removed the five disposable PostgreSQL databases, the separate Redis process and temporary private storage. The development database was outside verification. The three unrelated workspace changes retain their original combined diff fingerprint. This checkpoint is ready for architectural review before the customer workflow. Deployment still requires a write fence and explicit verification of the deployed worker pool.
