# Phase 3.6 financial correctness, integration and performance audit

## Recommendation

At this checkpoint, narrow normalization met the duration, page-write, publication and worker-memory targets in the recorded development environment. The minute scheduler took 217.8–218.3 seconds to obtain replacement claims for two workers killed before a durable checkpoint, leaving the 180-second development target open.

Phase 3.6.1 addressed that finding with a ten-second sweep. The longest observed replacement claim with the scheduler, Redis and an available worker functioning was 170.127 seconds. The follow-up recommends architectural closure for development, pending approval. The broader capacity matrix and commercial release gates below remain open. [Phase 3.6.1 recovery and closure](PHASE-3.6.1-RECOVERY.md)

The approved starting commit was `01d5e7f40a8bfc704c2f9560f80216087cf1d576`. [Phase status](PHASE-3.6-STATUS.md) records the verified implementation checkpoint and the outstanding work. [Financial invariant matrix](PHASE-3.6-INVARIANTS.md) traces the approved domain rules across application, PostgreSQL and verification layers. [Benchmarks](PHASE-3.6-BENCHMARKS.md) record individual samples, resource measurements, plans and failure recovery. [Phase 4 input boundary](PHASE-4-INTEGRATION-BOUNDARY.md) describes the read-only interface and the remaining decisions.

## Findings register

| ID | Severity | Confirmed evidence and root cause | Remediation and verification | Remaining risk |
| --- | --- | --- | --- | --- |
| P36-001 | High, performance | The 10,000-row pre-change run needed 187.344 s active and had 638 ms page-write p95. The representative 32-row delivery had 459 query events. Nested per-row locks, pin checks, existing outcome lookups and writes dominated client SQL time. | Move live authority, source and prefix checks to the locked page. Prefetch exact stable keys and bulk insert independently classified outcomes. Preserve sequential comparison of repeated keys. Verified 48 events and a 14.158 s candidate sample. | The full cold/repeat matrix remains open. Overlap spends most write time in accepted-history comparison. |
| P36-002 | Medium, read performance | Actual Chrome traces attributed 70 of 129 statements on the Prepared import page to repeatedly establishing tenant context. The 43-statement active reprocessing tick rebuilt history, actions and associated records. | Reuse membership only within the authenticated HTTP request. Recheck on each subsequent request. Poll a narrow scoped state and render on a visible state or role change. Verified in Chrome and scoped Livewire tests. | Prepared-page rendering still includes 60 statements. Deep preview and larger tenant catalogs need production-shaped measurements. |
| P36-003 | High, recovery | Two real kills before a durable checkpoint required replacement claims at 218.270 and 217.800 seconds. A 120 s lease with minute-based discovery and a subsequent 15 s backoff can require a second minute boundary. | Phase 3.6.1 used a ten-second background sweep with database deadlines on the initial scan. PostgreSQL authority, lease, retry backoff and fencing were preserved. | The follow-up met the development target in repeated live drills, including later retry backoffs. Architectural review is pending. See the [timing evidence](PHASE-3.6.1-RECOVERY.md#recovery-results). |
| P36-004 | High, integration | The approved baseline exposed current published transactions and holds but no capture across two source sequences. Separate live pages could observe later publications or new ambiguity within the same traversal. | `PublishedInputs` captures both cutoffs in one statement, restricts pages and projections to the captured sequence, and separately checks current holds. Independent PostgreSQL connections verified a publication crossing that boundary. | Phase 4 must approve run authority and decision-time locking or equivalent serialization. |
| P36-005 | Medium, database performance | The accepted-import filter took 51.780 ms against 10,400 canonicals and 502.687 ms against 103,999, probing the entire tenant catalog before the limit. The unfiltered full-size catalog used its date index and took 1.513 ms. At 101 accepted histories the transaction-detail read median reached 15.206 ms and subqueries revisited earlier observations. | Kept bounded results and existing indexes. Recorded plan and selectivity for a targeted comparison of possible access paths on both sparse and dense import filters. | Database work grows with history and filter selectivity. Application projections stay bounded at the measured scale. |
| P36-006 | Medium, verification harness | The cumulative Pest process under a 128 MiB cap exhausted allocation while `finfo` tried to allocate 7,356,416 bytes. Per-test instrumentation independently measured about 59 MiB used after the unit suite, 105–111 MiB later in Feature tests and a 132 MiB allocator high-water across the full corpus. | Add `composer test:bounded` to run Unit and small groups of PostgreSQL feature files in separate processes. All 360 tests and 2,960 assertions passed at 128 MiB. The usual one-process suite passed with a test-process-only allowance. | The profile did not isolate a single retention source. Production limits were preserved. Worker narrow and near-limit CSV peaks were 52.5 and 60.5 MiB. |
| P36-007 | Medium, operational | An irrecoverably failed source head blocks later normalization work on its source. That is the approved ordering rule and tests confirm independent sources still progress. | Document support triage and escalation below. | Source abandonment, corrections or supersession need a financial lifecycle decision before implementation. |
| P36-008 | Low, internal checkpoint verification | The previous writer checked that each supplied row belonged to the publication and had a larger position than the cursor. It did not independently verify the supplied rows were the exact prefix. Normal replay supplied them in order and the publication aggregate protected cardinality. | Validate the bounded next `(row ID, position)` prefix before writes. A regression test skips a published input position and proves unchanged cursor, zero provisional evidence and successful exact replay. | The supplied interpreted values still originate from the existing pinned evaluator. |

## Customer read verification

Chrome used synthetic accounts and the same PostgreSQL, private disk and application security paths used by the audit. Counts include authentication, tenant resolution, Filament and Livewire framework work. Durations are instrumented single observations and include request lifecycle overhead. Separate runs can have different framework boot and machine load. The baseline trace included 22 membership, 18 organization and eight user queries for the catalog. In Prepared details most statements originated from tenant setup, action projection and status queries. The active poll originally ran 30 statements attributed to tenant context alone.

| Request | Baseline statements / ms | Candidate statements / ms |
| --- | ---: | ---: |
| Transaction catalog, 15 visible rows | 49 / 199.5 | 22 / 107.7 |
| Prepared import with completed normalization | 129 / 259.5 | 60 / 180.6 |
| Eligible v1 import | 92 / 167.8 | 21 / 85.7 |
| Active reprocessing initial page | 67 / 140.2 | 20 / 77.3 |
| Livewire active poll, unchanged | 43 / 109.0 | 9 / 82.2 |
| Livewire completion refresh | 70 / 224.5 | 17 / 93.6 |
| Historical publication preview | 96 / 164.8 | 23 / 83.6 |

Request-local membership reuse applies only to the Filament presentation boundary. Mutations continue to recheck authority under their database locks, and protected evidence queries keep their existing policies. The poll responds to changes in the lease-derived display state, source status, role, workflow revision and the publication. It retains explicit full refresh. Tests verify a forged poll snapshot is rejected, a revoked member cannot continue polling, and replacement renders after a publication.

## Reprocessing and historical compatibility

The synthetic Payments equivalent retained v1's five rows and its Invalid revision. V2 skipped the formatted empty position 6 and published four rows on the original checksum. Fresh Passed validation and Prepared confirmation pinned the v2 publication. Four transactions and their observations materialized from the replacement. A separate v1 CSV had a Passed validation and two published canonical records. An archived copy of the approved application read both datasets and reproduced the exact Prepared, publication, validation, execution, canonical and observation digests. The exercised persisted versions were parser 1 and 2, evaluator 1, normalizer 1, and currency catalog edition 1. The existing suites exercise test-only alternate and unavailable versions. The larger overlap used the same evaluator and normalizer rules.

The PostgreSQL historical and reprocessing suite verified duplicate upload identity, incompatible layout signatures, historical audit and diagnostics, committed cleanup protection, expired lease at commit, and admission rejection for confirmed and normalized evidence. Disabling reprocessing admission after a request was admitted still allowed the stored request to publish. The real worker capability probe reported its configured release, worker PID, probe ID and parser versions 1 and 2. `INGESTION_WORKER_RELEASE` is diagnostic metadata. The admitted profile and exact stored evaluator, normalizer and catalog pins select financial behavior.

A real Horizon worker from the archived v1-only `d31c6fda556fb4388c2a901aff355680afd0c365` build handled a v2-pinned parse request. It failed with `parse_unsupported` and produced no staging rows or publication. An authorized retry under the capable build kept the original checksum and v2 pin, published both source rows once and returned the batch to mapping. The newer application distinguishes positively unavailable versions with `parse_version_unavailable`.

Deploy schema changes during a measured ingestion write fence. Deploy a history-compatible worker release before enabling new admission, set the immutable release identifier, recycle long-lived worker processes gracefully, and verify an actual capability probe for each worker pool. Confirm recovery after a controlled replacement, then enable new admission. Rollback after replacement requires a history-aware application with all referenced implementations and the upgraded schema. A prior build that understands only one publication cannot serve that history. Keep automatic release identifier injection as a Phase 9 improvement. The compatible rollback rehearsal did not restore a production backup or exercise production deployment.

## Unrecoverable normalization source head

Support can inspect the scoped organization, source, import, normalization execution, source sequence, recorded status, safe failure code, work revision, committed cursor/counts, due time, one-attempt chronology, exact parser/evaluator/normalizer/catalog pins, release capability and publication audit. Correlate with guarded PostgreSQL and worker health diagnostics. Restrict operators to the relevant tenant scope and existing original-evidence controls.

| Failure class | Operational action |
| --- | --- |
| Transient PostgreSQL, Redis, worker or storage infrastructure failure | Restore service, let the scheduler recover eligible work, or use the existing authorized retry after a terminal failure. Verify current head and committed counts from PostgreSQL. |
| Missing historical parser, evaluator, normalizer or catalog implementation | Restore and verify a release that resolves the exact stored pin. Recycle the worker and retry the same intent. Escalate when the implementation cannot be restored. |
| Original object temporarily unavailable | Restore availability through the private evidence storage procedure and verify registered length and checksum before retry. |
| Original unavailable permanently or digest mismatch | Preserve the registration, surrounding evidence and audit trail. Escalate to the data custodian and architecture owner. Seek restoration of the verified original object under the evidence policy. |
| Invalid historical contract | Preserve Prepared evidence and version pins. Determine whether a compatible implementation or recoverable operational fault explains the failure. Escalate a financial lifecycle decision if exact replay cannot proceed. |
| Irrecoverable system-level failure | Open an incident with a protected synthetic reproduction, restorable evidence inventory, blocked source scope, affected later executions and recovery attempts. Keep later executions blocked on that source until an approved decision is available. |

Skipping the source head could admit later observations ahead of missing financial evidence. Any proposal for abandonment, supersession, correction or restoration must define immutable lineage, operator authority, audit, ordering, existing holds and effects on captured reconciliation inputs. That design requires separate approval.

## Retained release gates

| Gate | Resolution checkpoint |
| --- | --- |
| Historical currency coverage toward 2000-01-01 where authoritative evidence permits | Separate approved catalog checkpoint before commercial release. |
| SYP denomination identity and reliable source evidence | Separate product and financial architecture approval before any SYP support. Review the exclusion before release. |
| Production HTTP upload sizing | Phase 9 deployment-shaped reverse proxy, PHP and application verification. |
| S3-compatible private storage | Phase 9 deployment-shaped queue, object access, checksum, failure and cleanup tests. |
| Deep-page ingestion previews | Phase 9 catalog-scale plans and customer duration evidence. |
| Cleanup traversal bounds and monitoring | Phase 9 operational telemetry and workload sizing. |
| XML resource-access verification | Phase 9 before untrusted production exposure. |
| Financial evidence retention policy | Phase 9 before production customer evidence. |
| Backup and restoration rehearsal | Phase 9 database and private storage restoration of exact versioned evidence. |
| Unrecoverable normalization source-head policy | Review at Phase 3 closure. Resolve the product and operational release policy before customer rollout. |
| Migration sizing and operational deployment procedure | Phase 9 before migrating commercial history. Measure data-volume, lock and write-fence duration using deployment-like data. |

Retain the UX backlog for a targeted customer checkpoint. It includes a searchable tenant-scoped import relationship dropdown, authorized External ID column, simpler date terminology, customer-facing result labels, direct access to conflicts and rejected outcomes, visible eligibility, clearer evidence lineage and more prominent filenames.

## Regression and quality

- Full PostgreSQL 18.7 regression passed **360 tests and 2,960 assertions** with Xdebug off and a process-local 512 MiB allowance. An initial run inherited the benchmark Redis queue and left a synchronous test job undispatched. With the synchronous test queue explicitly restored, the complete suite passed.
- `composer test:bounded` passed the same 360 tests and 2,960 assertions with the default 128 MiB CLI cap. Its separate processes ran 166 unit cases and PostgreSQL groups of 67, 85 and 42 cases. The one-process 128 MiB run also exhausted memory with the correct synchronous queue, later in the Customer Transactions suite at the same `finfo` allocation.
- Larastan, isolated-candidate Pint, Vue typecheck, Vite build, Blade compilation, English/Arabic keys and placeholder parity, and `git diff --check` passed.

## Preservation and scope

Audit writes used separate PostgreSQL databases, disposable Redis instances and isolated private storage. The existing development database and evidence store were outside the audit connection and storage paths. After verification, the audit services, synthetic originals, private storage and temporary probes were removed. The original unrelated edits in `AGENTS.md`, `app/Providers/HorizonServiceProvider.php` and `bootstrap/providers.php` retain their combined Git diff SHA-256 `bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646`. Phase 4 implementation awaits separate architectural approval.
