# Phase 4.2 status

Approved starting checkpoint `b63e5fd9d40d47f648ea22992cebfaf6afd07604`. The five unrelated edits had combined diff SHA-256 `653358fd32515df82f13388fbf43a0864a4f5d5c21695f7e6f0255196aa72322`.

Phase 4.1 is approved for continued development. Phase 4.2 authorizes immutable run admission, shared source-publication coordination, historical availability at the captured purpose revision, and bounded checkpointed input loading. Exact shared reference remains the only approved initial strategy. Historical claim intervals use an inclusive opening and exclusive closing revision. The production database continues to enforce revision zero pending authoritative claims. Search, matching, decision application and worker recovery remain later gates.

| Unit | Implementation | Verification |
| --- | --- | --- |
| Baseline and integration review | Reviewed configuration, source-publication locks, published projections, membership, audit and the prior architectural decisions. | Confirmed starting checkpoint and unrelated diff fingerprint. |
| Run admission and storage | Added scoped admission, immutable pins, canonical fingerprint, audit and two PostgreSQL tables. | Fresh migration, cross-tenant constraints, exact replay, blocked DDL, populated migration and rollback passed. |
| Input traversal and authority | Added exact initiating-member authority, revision-zero availability, bounded input loading, PostgreSQL prefix/checkpoint enforcement and authorized historical reads. | Verified separate side markers, UTC/nullable evidence shape, byte-exact integer projection, sparse traversal, currency filtering, historical availability and exclusion behavior, invalid page writes and checkpoint rollback. |
| PostgreSQL verification and performance | Added feature fixtures for independent PostgreSQL races, historical replay and migration. Measured admission and loading on published development fixtures. | Focused Reconciliation, published input, normalization concurrency, Tenancy and Identity checks passed 78 tests and 625 assertions. After tightening the revision read, all eight race cases passed again with 28 assertions. Measured 1,000 and 10,000 canonicals per source and ran a production-limit sentinel verification with a bounded predecessor fixture. |
| Regression and handoff | Updated architecture, integration boundary, decisions and roadmap. | Final full and bounded 128 MiB regressions each passed 410 tests and 3,276 assertions. The first bounded attempt overlapped another suite on a shared fake evidence root and produced fixture failures. Isolating its storage root resolved those failures. Larastan, isolated Pint, Vue typecheck, temporary Vite build, 24 translation keys and placeholder checks, documentation links and whitespace checks passed. |

## Implemented boundary

The [migration](../database/migrations/2026_12_06_001400_create_reconciliation_runs.php) adds `reconciliation_runs`, `reconciliation_run_records` and the configuration alternate key that qualifies organization, purpose, ordered source IDs and roles. The run freezes the exact configuration version, cutoffs, dates and currency, purpose revision, policy implementation versions, membership provenance, admitted time and canonical UUID fingerprint. The [run contract](RECONCILIATION.md#5-runs-snapshots-and-final-results) defines the ordered serialization and replay precedence. Historical display names come from current separately scoped configuration and source metadata. Actor, source roles, policy and other financial facts remain pinned.

Admission runs on one PostgreSQL READ COMMITTED connection with a 500 ms lock timeout and 3 s statement timeout. It locks organization, actor, ascending source IDs, financial purpose and configuration in that order. Purpose and configuration locks are shared, as are the source locks that conflict with normalization publication. The run insert and its allowlisted audit share the transaction. Existing exact UUID replay under current permissions returns the established boundary even after archive. Left and right keyset pages commit with their own exact durable checkpoints, then seal as `inputs_loaded`. Transient rollback resumes the same cursor under the original verified member. Cancellation and adoption belong to the later lifecycle.

Revision zero makes every canonical unclaimed in its purpose and leaves its existing holds intact. A nonzero revision without authoritative history fails closed. Isolated SQL fixtures verify opening inclusivity, closing exclusivity, purpose and tenant scope, and loading after later advancement. The production schema continues to keep purpose revisions at zero. Phase 4.4 must supply the historical claim adapter and revision advancement.

## PostgreSQL timelines and preservation

| Independent-connection case | Observed result |
| --- | --- |
| First admission held open, same UUID submitted concurrently | Observed unique-index wait in `pg_stat_activity`. After commit both returned the same run and one admission audit existed. |
| Normalization publishes both source heads before admission can acquire its source locks | Admission waited on `data_sources`. Its fresh capture after publication returned cutoff 1 for both sources. |
| Admission holds its source locks before the normalization publisher starts | Real `CommitNormalization::publish` waited for the source row. Admission kept cutoff 0; a fresh run captured cutoff 1. |
| Synthetic purpose clock advances under an exclusive row lock | Admission waited and captured revision 3 after commit. Loading with the production adapter recorded `availability_unavailable`. |
| Configuration or source archives while admission waits | The current read after each lock rejected the new request. An already authorized exact replay retained its pins after archival. |
| Membership is revoked or verification is removed while admission waits | The locked organization or user read delayed admission. The current authority check then rejected it and inserted no run. |
| Later references, conflicts, rejections and new canonicals publish | The old run still loaded three canonicals, the original reference and original holds. A fresh capture loaded four, with the new ambiguity and holds. The existing current eligibility query saw the later conflict on an old captured record. |
| Page insert or checkpoint fails | No record or cursor advanced. PostgreSQL rejected direct skipped, forged, duplicate and uncheckpointed rows and premature exhaustion. |

The populated migration rehearsal hashed ordered Data Sources, imports, raw-row records, validation, normalization, canonical and observation rows, configuration versions and purpose rows. Applying the run schema, loading a run and rolling the schema back left the baseline fingerprint unchanged. An exclusive configuration-table blocker yielded SQLSTATE `55P03` and no partial run schema. The older Phase 4.1 rollback rehearsal now removes and restores its dependent Phase 4.2 schema in migration order, preserving its original assertions.

A separate disposable timestamp probe retained civil date `2026-09-17`, UTC instant `2026-09-16T23:00:00Z` and reference `000A` with their accepted observation pointers.

## Development measurements

PostgreSQL 18.7 in local Docker, PHP 8.5.12 at 128 MiB on macOS 27.2.1 arm64. Each workload used independent published USD exports over five civil dates, a stable-key left source and row-identity right source. Setup used the existing parser, validation and normalization actions. Measurements used a separate disposable database and private test-storage path on the same host as regression work. The final run reused the populated benchmark catalog. Setup took about 4 and 42 seconds and is excluded below. One full load per size, five admissions, five historical page reads. Times are milliseconds. Reported query counts are Laravel SQL events and exclude internal PostgreSQL trigger statements.

| Check | 1,000 per source | 10,000 per source |
| --- | ---: | ---: |
| Admission p50 / p95, SQL statements | 29.056 / 44.394, 22 | 38.464 / 40.135, 22 |
| Last admission source lock / cutoffs / purpose lock SQL | 0.76 / 0.98 / 0.71 | 1.03 / 1.55 / 0.99 |
| Full load elapsed, pages | 23,106.101, 16 | 8,934.705, 158 |
| Page wall p50 / p95 / max, SQL statements | 1,359.157 / 1,701.772 / 1,701.772, 11 | 53.470 / 75.838 / 127.882, 11 |
| Source traversal / bulk insert / checkpoint update SQL p95 | 1,630.05 / 43.57 / 6.59 | 16.68 / 25.20 / 6.93 |
| Checkpoint response through outer commit p95 / max | 40.715 / 40.715 | 5.299 / 40.679 |
| Historical 128-row page p50 / p95, SQL statements | 6.337 / 8.047, 4 | 7.119 / 10.731, 4 |
| PHP allocator peak after setup, process max RSS | 60.5 MiB, 81.6 MiB | 64.5 MiB, 81.6 MiB |
| Captured-row heap / index growth | 304 / 216 KiB | 3,080 / 2,272 KiB |

Source and purpose locks used their scoped indexes and touched four and three shared buffers. The fresh revision read under the shared lock used the purpose primary key and two shared hits, at 0.069/0.029 ms server execution. The final cutoff aggregate took 0.043 and 0.055 ms with few executions. The first benchmark on a smaller catalog loaded the same sizes in 0.641 and 6.442 seconds. In the repeated 1,000 case the Transactions accepted-evidence subquery joined through `import_rows_validation_revision` first and made repeated observation probes. Its server plan took 1,272.294 ms and 1,824,085 shared hits. The repeated 10,000 case used `transaction_source_date` and direct observation and import-row key lookups, with 3.277 ms and 1,517 hits. The slower 1,000 sample exceeded the proposed 3 s input-loading target. The number of application statements remained bounded.

The final historical plans used a scoped primary-key scan and sort at 1,000 (0.861 ms and 2,021 hits) and the dedicated keyset index at 10,000 (0.140 ms and six hits). One initial 10,000 history plan used the primary key and scanned 9,488 rows before sorting, with 20,139 shared hits and 11.490 ms. Later repeats before and after explicit ANALYZE used the keyset index with seven hits and 0.100/0.106 ms. Keep projection join-order sensitivity and immediate historical read plans on the larger-volume review.

An intentionally held admission in the final benchmark caused the independent normalization publisher to reach its existing 500 ms lock timeout after 534.732 ms elapsed. After release the same publisher committed in 33.630 ms, and the next admission observed cutoff 1. The contention drill confirms behavior under a deliberate hold. Ordinary admission and loading figures above exclude that drill.

The 100,000-input limit was verified with the production ceiling and a test-only checkpoint placed one row below it. Two real remaining canonicals triggered the overflow sentinel, retained the earlier checkpoint and produced `scope_exceeded`. A separate 135-record filtered test proved the normal exact prefix across multiple physical pages. These are bounded correctness fixtures. The 100,000-per-source volume, production migration sizing, candidate performance, and authoritative decision performance remain capacity gates.

## Handoff

Phase 4.2 implementation and verification are complete at the commit containing this record. Both disposable PostgreSQL containers were removed. The five unrelated edits retained their starting fingerprint, and development PostgreSQL, Redis and private evidence storage were outside these operations. The inherited commercial gates remain open. Architectural review must approve the [candidate completeness and abstention policies](RECONCILIATION-DESIGN-DECISIONS.md#approval-boundaries) before Phase 4.3.
