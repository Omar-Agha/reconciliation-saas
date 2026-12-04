# Phase 3.4 status

## Baseline and scope

2026-12-04. Phase 3.3 checkpoint `bc07eb5` on `main`. The inherited verification was 294 PostgreSQL tests, 2,210 assertions, Larastan and isolated-candidate Pint. Those tests used synthetic normalization claims. Phase 3.4 is the first production execution lifecycle.

Local edits at intake (SHA-256):

| File | SHA-256 |
| --- | --- |
| `AGENTS.md` | `a79f69ab53d3575c28151bff82afcdc2995b56940d473f3ae8d7403a9ab32f4c` |
| `app/Providers/HorizonServiceProvider.php` | `87652a2a81a32969ba1fec27bb6f1db753df241f2be82744a9a50d509b7470f1` |
| `bootstrap/providers.php` | `8daf66da81a59ae77504f2f9d0146066962678a1466c562da08526414933c5fe` |

## Implementation and verification units

| Unit | Implementation | Verification |
| --- | --- | --- |
| Repository assessment | Existing writer takes organization KEY SHARE, source UPDATE and execution UPDATE before canonical identity locks; per-row transactions can participate in an outer transaction. Source contract, validation and Prepared parse pins have scoped FKs; publication queries gate creation and observations on a terminal published execution. FinancialEvaluators resolves exact versions. Prepared member replay requires original download permission. | Reviewed migrations, services, tenancy, audits, Phase 2 reviews and queue configuration. |
| Admission, retry and status | Actions and safe DTO implemented. Member writes recheck permission, use the existing attestation in the admission transaction and audit before dispatch. | Focused PostgreSQL verified Owner/Admin, Analyst, Viewer, platform-only, cross-tenant, archived, revoked, idempotent and audit-failure behavior. |
| Prepared worker authority and claims | Shared pinned traversal, separate fenced worker entry and database-time source-head claims implemented. | Focused tests verified sparse CSV/XLSX, claim scope, token, revision, cursor, expiry, context restoration, alternate defaults and unavailable historical implementations. |
| Atomic pages and publication | 32-row pages, scoped writer, checkpoint and audited publication implemented. Added deferred lease check and claim-start cursor in an additive migration. | Verified rollback of an expired page at commit, SQLSTATE 40001 page rollback, restart from cursor, one publication audit, and mixed and all-rejected publication. |
| Queue, sweep and recovery | Three-ID default-queue job, after-commit reservations, 100-head minute sweep and bounded backoff implemented. | Independent PostgreSQL scheduler contenders reserved once. Isolated Horizon recovered all eight termination boundaries and a Redis outage. |
| Financial integration, concurrency and fault drills | Added targeted PostgreSQL tests and an isolated temporary Horizon probe. | 15 focused tests and 161 assertions passed. Horizon published both CSV and XLSX. |
| Performance and release checks | Measured bounded worker slices, queue delay, database plans and publication. | Full regression passed 309 tests and 2,371 assertions. Larastan, isolated-candidate Pint, fresh and additive migration checks and historical replay comparison passed. |

## Application and database verification

- `StartNormalization`, `RetryNormalization` and `NormalizationStatusQuery` enforce admission, retry and member-read authority. Stable-mode assurance is bound to admission. The request and retry audit records commit before dispatch.
- `NormalizationAuthority`, `NormalizationLifecycle`, `PreparedImportQuery` and `PreparedNormalizationPage` carry the exact fenced scope and historical input. The original member reader remains protected by download permission. The historical evaluator, normalizer and first catalog edition retain their behavior.
- `RunNormalization`, `CommitNormalization` and `WriteNormalizationOutcome` implement bounded writes and atomic audited publication. An additive migration adds the claim-start position and a deferred wall-clock fence. Fresh PostgreSQL 18 migration passed. Applying the rollback and additive migration on the isolated populated database retained fingerprints for all eight inspected evidence, financial and audit tables, including 10,639 input rows and outcomes and 13 executions.
- `NormalizePreparedImport`, `DispatchNormalization` and `DispatchPendingNormalizations` integrate with the existing default Horizon queue and minute scheduler. No infrastructure or package dependency was added.
- The focused Pest files cover the execution life cycle, PostgreSQL races and version changes. The stable overlap fixture produced one new canonical, one compatible observation, one conflict and one trusted-key rejection in the second execution. Before the second publication, the first execution stayed readable and no new observation, reference ambiguity, description, hold or provisional canonical was visible. A third entirely rejected execution published one outcome and zero canonicals. The sparse row-only fixtures published 39 CSV and 42 XLSX canonicals and preserved exact amounts, date, validation and source-cell history.
- Separate database processes verified duplicate starts, immutable source sequence, another tenant admitting while an organization was locked, competing claims and sweeps, a member waiting for the worker organization lock, independent same-tenant workers, stale lease rollback, an expired replacement claim, publication versus duplicate delivery and stale revision versus retry. An injected SQLSTATE `40001` rolled back the second page and retained 32 outcomes. The failed head blocked its follower while another tenant completed. End-to-end recovery left one outcome per input with no duplicate audits or orphan records.
- Admission and publication audit failures rolled back their respective visibility transitions. A publication audit failure left the earlier 34 committed outcomes private. A manual retry published them once.
- A read-only development replay returned 29 rows from 10 historical Prepared batches. The interpreted row fingerprint matched the approved `bc07eb5` reader exactly, `23c8608c97962a50a4c248f13cb9288cc9dab6253c49cdfe5add08c673eb36a4`. No development data was reset or written.

## Redis and Horizon interruption drills

Disposable PostgreSQL 18, isolated Redis with AOF, private storage and identifiable Horizon processes ran the production job and scheduler. Temporary instrumentation in a disposable copy signaled each boundary. Each targeted process was terminated with SIGKILL. The watcher checked Redis reservation before terminating a Horizon worker, and polled actual `schedule:run` every three seconds after the terminations. The deployed schedule remains every minute. A sweeper starting just before eligibility can add almost one minute at each scheduling boundary, including the eligibility change after an abandoned-claim backoff.

| Termination point | Durable visible state at interruption | Time to publication after termination |
| --- | --- | ---: |
| Admission committed, before enqueue | Pending, zero outcomes | 77.18 s |
| Claim acquired, before a page | Processing, zero outcomes | 143.61 s |
| During the page transaction | Processing, zero committed or visible outcomes | 143.26 s |
| After first page commit, before continuation or acknowledgment | 32 committed, zero visible | 124.75 s |
| After exhaustion, before publication | 8 committed, zero visible | 124.22 s |
| During publication before commit | 9 committed, zero visible and zero publication audits | 123.23 s |
| Publication committed, before acknowledgment | 10 visible, one publication audit | Published 0.71 s before termination and retained the same counts after broker redelivery |
| Scheduler reservation committed, before enqueue | Pending, zero outcomes | 76.90 s |

With Redis stopped, another request committed and the dispatcher recorded a safe dispatch failure. On restarting Redis, the scheduler recovered the request. Publication took 79.02 s from the accepted request. Both attempts to recover a no-progress claim observed the 15-second backoff. Each finished execution had one request audit, one publication audit and exact row/outcome cardinality. The first drill attempt exposed a repeated-stop defect in the temporary instrumentation. The final rerun used one-shot markers and naturally elapsed PostgreSQL leases and reservations. No instrumentation is in application code.

## Preliminary workload results

PHP CLI used a 128 MiB memory limit and the Horizon supervisor used 128 MiB worker memory. Production timeout ordering was 60 s job, 70 s supervisor, 90 s Redis redelivery and 120 s PostgreSQL lease. The workload and neighboring source were admitted during the worker-termination run. The later sparse XLSX ran on restarted Horizon.

| Workload | Committed outcomes and canonicals | Active worker | Initial Redis queue wait | Pages and longest slice | Publication | Peak PHP / worker RSS |
| --- | ---: | ---: | ---: | --- | ---: | ---: |
| 10,000-row Prepared CSV | 10,000 each | 175.47 s | 57.95 s | 313 pages across 10 slices, 18.71 s max | 18 ms | 50.5 / 82.53 MiB |
| Independent 512-row CSV | 512 each | 9.12 s | 58.95 s | 16 pages in one slice | 17 ms | 50.5 / 82.58 MiB |
| Sparse 42-row XLSX | 42 each | 0.98 s | 2.46 s | Two pages in one slice | 18 ms | 50.5 / 82.16 MiB |

The 10,000-row page write median was 536 ms, p95 was 680 ms and max was 1,043 ms. Page size was 32 with one lookahead. Healthy continuation messages in the sample spent 3–6 ms in Redis. The preliminary p95 exceeds the 250 ms development target. Repeated per-row fencing, identity and evidence statements are the first costs to examine in Phase 3.6. Wide rows, hot-key history growth, production queue wait, the larger workload matrix and capacity targets remain unverified.

The tiny execution catalog used sequential scans for the due-work and source-head probes. The exact predicates match the existing partial indexes. The deep 33-row lookahead ran in about 0.1 ms and used `import_rows_position_unique` for the scoped keyset. The exact scoped publication aggregate took 1.72 ms on the 10,000-row fixture, where PostgreSQL preferred a sequential scan because that execution owned most observations. The recorded publication transaction took 18 ms. A separate 32-row delivery recorded 458 Laravel query events, including its claim, replay, page writes and publication. The isolated database contained zero orphan canonicals and zero persistent failed-job records after the rerun. See the [execution design](TRANSACTIONS.md#15-implemented-phase-34-execution) for scope and failure rules.

## Review and handoff

The implementation, three focused Pest files and fixture scripts, migration, and Phase 3 status, Transactions and decision records are the authorized candidate. Full regression used the guarded `reconciliation_test` database with a process-local 512 MiB allowance. Worker measurements used the release-like 128 MiB limit. Frontend files and shared frontend contracts were outside the phase. The three unrelated developer files matched the initial hashes and Git diff byte-for-byte.

The next action is architectural review, including the measured performance gap and operational treatment of an unrecoverable source head. Phase 3.5 begins after approval. Keep the historical currency coverage requirement, SYP exclusion and all Phase 2 production gates in effect.
