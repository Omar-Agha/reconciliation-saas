# Phase 3.6 performance and recovery measurements

## Environment and measurement definitions

The approved checkpoint was `01d5e7f40a8bfc704c2f9560f80216087cf1d576`. The arm64 MacBook Air host reported eight logical CPUs and 8 GiB of RAM. Docker Desktop made three CPUs and 2.84 GiB available to its VM. PostgreSQL 18.7 and Redis 8.12.0 used disposable Docker-managed storage. Redis had AOF enabled. PHP CLI 8.5.12 ran on the host with Xdebug off and a 128 MiB normalization worker allocation limit. Originals were on an isolated local private disk under `/private/tmp`. The checkout was on an external SSD.

PostgreSQL used 128 MiB `shared_buffers`, 4 MiB `work_mem`, 64 MiB maintenance memory, 100 connections, a five-minute checkpoint timeout, 1 GiB `max_wal_size`, and an advisory 4 GiB effective cache size. `fsync`, full-page writes and synchronous commit were enabled. The audit enabled `pg_stat_statements`, I/O timing, WAL I/O timing and PL/pgSQL function timing. Statement planning statistics were disabled. PL/pgSQL timing totals nest. Runtime writes used 500 ms lock and 3 s statement timeouts. Durable constraints and triggers were active. The default worker used a 60 s job limit, 70 s supervisor timeout, 90 s broker retry, 120 s PostgreSQL lease and 75 s enqueue reservation. The scheduler ran once per minute for the recovery drills.

Active time sums elapsed worker slices from claim attempt through replay, writes, checkpoint and audited publication or continuation. Page timing surrounds the complete write transaction including commit. Wall time is from durable admission to PostgreSQL publication. Redis wait is from Horizon enqueue to reservation, separate from a PostgreSQL scheduler delay. PHP peak is the worker allocator high-water mark. RSS is sampled at approximately one-second intervals. Broker and database event timing instrumentation used synthetic scopes and no financial bindings. The original and candidate share the same 32-row page and lookahead. Fixture creation, parse, validation and confirmation finish before the normalization clock starts.

## Normalization before and after

Narrow workloads contain four-column CSV rows with a supported date, `1.00 USD`, exact synthetic identifier text and row identity. Every row must materialize. Historical Phase 3.4 reported 175.47 s active, 57 rows/s, 536 ms page median, 680 ms p95, 18 ms publication and 458 SQL events on the 32-row probe.

| Workload          | Active s |  Wall s | Rows/s | Page p50 / p95 / max ms | Publication ms | Peak PHP / sampled RSS MiB |
| ----------------- | -------: | ------: | -----: | ----------------------- | -------------: | -------------------------- |
| Approved, 1,000   |   18.902 |  20.847 |   52.9 | 554 / 845 / 982         |             14 | 52.5 / 83.03               |
| Candidate, 1,000  |    1.499 |   3.164 |  667.1 | 26 / 37 / 48            |             21 | 52.5 / 84.23               |
| Approved, 10,000  |  187.344 | 188.994 |   53.4 | 571 / 638 / 1,299       |             30 | 52.5 / 83.58               |
| Candidate, 10,000 |   14.158 |  15.720 |  706.3 | 28 / 33 / 60            |             23 | 52.5 / 83.91               |
| Candidate, 99,999 |  142.064 | 143.685 |  703.9 | 28 / 36 / 118           |             52 | 52.5 / 83.92               |

Each primary row in the table represents one run. The two 10,000-row runs spent 181.414 s and 8.629 s inside page transactions respectively. The 99,999-row run spent 87.648 s in page writes. Remaining active time includes exact replay, claim and continuation work, final publication and worker overhead. Initial broker wait was 1.488 s at approved 10,000 and 1.501 s at candidate 10,000. At candidate 99,999 it was 1.475 s and median continuation wait was 10.3 ms. No deadline or job-timeout recovery was needed. An independent one-row-per-input count and exactly one audit were verified for each run.

### Warm-repeat variability

New synthetic sources and imports used the same narrow width and shape. Each candidate row below adds four process restarts with a progressively populated database to the corresponding observation above. The first run used the isolated database freshly populated for the audit. It was warm after Prepare. These samples represent warm development measurements. They do not represent five cold starts or independent hardware replicates.

| Rows   | Active samples s                       | Active median s | Wall samples s                         | Page-write p95 per run ms | Publication ms     | Max PHP / sampled RSS MiB |
| ------ | -------------------------------------- | --------------: | -------------------------------------- | ------------------------- | ------------------ | ------------------------- |
| 1,000  | 1.499, 1.598, 1.612, 1.560, 1.274      |           1.560 | 3.164, 3.179, 3.234, 3.112, 2.859      | 37, 39, 40, 39, 32        | 21, 17, 19, 18, 18 | 52.5 / 84.33              |
| 10,000 | 14.158, 13.765, 16.506, 15.824, 13.697 |          14.158 | 15.720, 15.708, 18.388, 17.489, 15.472 | 33, 35, 58, 48, 39        | 23, 21, 28, 17, 20 | 52.5 / 84.05              |

The 10,000-row candidate warm page maximum ranged from 60 to 491 ms. Browser, recovery and regression investigations shared the host during portions of the audit. Reported run p95 values use nearest-rank positions across pages. Five run samples do not warrant a tail-percentile claim across executions.

A cold PostgreSQL buffer-cache sample after restarting only the disposable database processed 1,000 narrow rows in 1.473 s active and 3.072 s wall. Page p95 was 33 ms and publication was 17 ms. Host filesystem caches were retained, and admission accessed metadata after restart. Cold and maximum-size repetitions remain limited to the reported single observations.

## Development target disposition

These are the existing [Transactions development expectations](TRANSACTIONS.md#development-expectations). The narrow 99,999-row thresholds concern active time and worker resources. Recovery measures time to a replacement claim from interruption while the scheduler, Redis and an available worker are functioning. Outage recovery is timed separately from restoration.

| Target                                       | Observed result                                                                                                                                             | Disposition                                                                                           |
| -------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| 99,999 narrow rows within 180 seconds active | 142.064 s row-only and 164.135 s stable identity                                                                                                            | Met in two single runs of distinct identity modes                                                     |
| Page-write p95 within 250 ms                 | 36 ms row-only and 44 ms stable initial                                                                                                                     | Met for those runs                                                                                    |
| Final publication within 1 second            | 52 ms row-only and 124 ms stable initial                                                                                                                    | Met for those runs                                                                                    |
| PHP allocator at or below 96 MiB             | 52.5 MiB for both narrow 99,999-row runs and 60.5 MiB for both wide fixtures                                                                                | Met for those runs                                                                                    |
| Worker RSS at or below 192 MiB               | At most 99.42 MiB sampled across the narrow and wide serial fixtures                                                                                        | Met in the observed samples                                                                           |
| Replacement claim within 180 seconds         | The minute cadence produced 218.270 and 217.800 seconds. The Phase 3.6.1 ten-second cadence reached at most 170.127 seconds with the scheduler functioning. | Failed at Phase 3.6. Met in the Phase 3.6.1 live follow-up under the stated availability assumptions. |

Phase 3.6.1 reports individual timing traces, a 15-second comparison, the host suspend interval, dispatcher overhead and separate normalization and shared-queue comparisons. [Recovery and performance follow-up](PHASE-3.6.1-RECOVERY.md)

## Dominant write cost

The 32-row direct production delivery probe recorded **459 to 48 Laravel query events**, 626.23 to 55.49 ms of client-side SQL time and 751.22 to 96.90 ms elapsed. This is a one-delivery attribution sample, separate from the Horizon runs. Laravel reported one additional event compared with the historical probe. It does not emit query events for every PDO savepoint or transaction commit.

1. Repeated authority and evidence reads dominated the baseline sample. Per-row source lock, organization lock, execution lock and source lookup were about 169 ms combined. Repeated live-claim/head checks accounted for about 111 ms. Evaluator pin, source row and contract checks accounted for about 123 ms. A redundant lookup of existing outcomes took 46 ms before inserting fresh rows.
2. Canonical and observation inserts plus sequence reservation represented about 139 ms in the same client sample. The PostgreSQL 10,000-row baseline recorded 2.873 s observation insert server time, 1.392 s canonical insert server time, and 0.270 s sequence reservation. The sizable gap between Laravel timing and PostgreSQL execution supports removing round trips. It includes client/driver and VM transfer overhead. It does not isolate Eloquent hydration or `fsync`.
3. PostgreSQL tracked about 0.83 s in the processing-check function and about 0.285 s in reciprocal origin functions across roughly 11,000 canonicals and observations already inserted in the open audit database. The actual candidate 32-row canonical `INSERT`, explained inside a rolled-back savepoint, took 4.053 ms on PostgreSQL, hit 609 shared blocks and wrote 24,465 WAL bytes. Its processing trigger took 2.092 ms for 32 calls. The creation FK took 0.502 ms. Deferred origin and commit checks are outside that single statement plan and remained enabled in actual delivery.
4. Checkpoint commit, audit INSERT and publication remain within page and publication measurements. Baseline audit INSERT was 5.29 ms in the 32-row probe. The 99,999-row publication aggregate measured 30.213 ms in the later plan. The active-time residual still combines replay, claim, continuation and application overhead. These timings do not resolve a separate numerical contribution for savepoints, lock acquisition vs waits, hydration, WAL flush or every evaluator step.

A bounded timing probe on two actual Horizon deliveries separated stages in the candidate. It used temporary copies of the live classes and recorded durations only. The sample ran during other isolated audit activity. The overlap page spends most of its time in history and comparison even with prefetched identities. These are per-delivery measurements, not distributions.

| Stage                                                       | Initial stable 32 ms | Overlap 32 ms |
| ----------------------------------------------------------- | -------------------: | ------------: |
| Initial claim acquisition                                   |                25.91 |         20.25 |
| Replay including pinned evaluation and its authority checks |                27.87 |         22.81 |
| Page authority under lock                                   |                 7.60 |          7.42 |
| Source prefix check                                         |                 0.88 |          0.98 |
| Normalizer v1                                               |                 2.14 |          3.53 |
| Scoped stable identity prefetch                             |                 3.06 |          6.57 |
| Accepted history and comparison                             |                 0.40 |        156.34 |
| Sequence reservations and financial inserts                 |                23.40 |         13.46 |
| Checkpoint UPDATE                                           |                 1.54 |          1.51 |
| Page transaction including commit                           |                46.38 |        201.87 |
| Publication audit INSERT and application wrapper            |                 2.51 |          2.82 |
| Publication transaction including audit and commit          |                13.40 |         15.36 |

Measured WAL position deltas were 15.78 MB for approved 10,000, 13.84 MB for candidate 10,000 and 147.53 MB for candidate 99,999. WAL positions are cluster-wide. Other isolated audit work and full-page image timing can increase this measure, particularly in warm repeats. At the end of the 99,999-row audit run the database allocated 14.29 MB heap and 18.82 MB indexes for transactions, 18.19 MB heap and 34.37 MB indexes for observations, and 45.47 MB heap and 19.91 MB indexes for import rows. These tables also contained earlier measurements. Compare the allocated heap and indexes with live counts when investigating table growth.

## Shape, overlap and hot histories

| Workload               | Outcome oracle and evidence                                                                                                                                                                                     | Active / wall s   |           Page p95 ms | Publication ms | PHP / RSS MiB |
| ---------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------- | --------------------: | -------------: | ------------- |
| Initial stable 10,000  | 10,000 canonicals, 447,875-byte CSV                                                                                                                                                                             | 15.454 / 17.373   |                    38 |             18 | 52.5 / 65.66  |
| Overlap stable 10,000  | 9,000 accepted observations, 500 conflicts, 400 new canonicals and 100 rejections. Accepted rows include fee enrichment and varying references. Rejections target already materialized keys. CSV 454,225 bytes. | 43.433 / 45.024   |                   167 |             16 | 52.5 / 73.19  |
| Initial stable 99,999  | 99,999 distinct trusted keys and canonicals, 4,677,828-byte CSV                                                                                                                                                 | 164.135 / 166.096 |                    44 |            124 | 52.5 / 66.91  |
| Overlap stable 99,999  | 89,999 compatible observations, 5,000 conflicts, 4,000 new canonicals and 1,000 trusted-key rejections. CSV 4,741,323 bytes.                                                                                    | 371.059 / 372.845 |                   134 |            114 | 52.5 / 78.88  |
| Rejection-heavy 99,999 | 20,000 each of unsupported currency, unsupported history, excess precision and out-of-range values. 19,999 missing-key rows use row fallback. CSV 4,668,935 bytes.                                              | 121.887 / 123.531 |                    33 |             93 | 52.5 / 84.03  |
| Wide CSV               | 99 rows × 128 columns, 31 cells of 8,192 bytes per record and 25,157,062 uploaded bytes. All 99 rows publish.                                                                                                   | 0.433 / 2.126     |  40 (four pages, max) |             13 | 60.5 / 99.42  |
| Wide XLSX              | 253 rows, 128 columns, 31 cells of 8,192 bytes per record, 64,668,024 worksheet XML bytes and 9,898,201 uploaded bytes. The last row is at physical position 100,000.                                           | 0.998 / 2.874     | 34 (eight pages, max) |             15 | 60.5 / 82.50  |

All rows above are single observations. The full overlap preserved exact `100` minor-unit USD amounts on all 103,999 canonicals across the two imports. The accepted-import predicate is expected to include 93,999 identities. The database oracle verified 93,999 accepted links, 11,749 accepted fee observations, 12,857 ambiguities and 6,000 distinct held identities. The two large stable workloads generated observed WAL position deltas of 260.70 MB and 442.02 MB. The narrow materialization duration target does not cover the heterogeneous overlapping export. The CSV approaches the cell, record and file upload limits. The workbook approaches the 64 MiB worksheet XML limit and exercises the maximum supported source position. Both use the normal parser, evaluator and Horizon publication paths.

One hot identity received 101 actual one-row publications. Seven detail reads at histories of 1, 10, 50, 100 and 101 had medians of 9.741, 10.544, 9.698, 13.358 and 15.206 ms respectively. The 101-entry sample ranged from 14.111 to 16.316 ms. The fee first appeared at observation 50 and remained `-1` minor unit. At observation 100 a different reference made the projection ambiguous. The applicable eligibility result stayed eligible throughout. Median one-row page writes including comparison were 22.0 ms for entries 1–10, 18.0 ms for 41–50 and 19.5 ms for 92–101. PHP high-water was 53.52 MiB at one entry and 55.52 MiB thereafter. SQL work increases even though the application receives at most two distinct values and one provenance pointer per field. The plan reads the history repeatedly for several fields. There is no extrapolated efficiency claim for many thousands of observations on one key.

## PostgreSQL plans

Single `EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS)` samples on populated synthetic evidence. The two hold plans use a hot key with zero matching holds. The overlap oracle verifies actual positive holds separately. The source-head and due-work samples used a small execution catalog and zero due rows. These illustrate access paths and do not establish throughput of heavily populated recovery queues.

| Query                                       | Execution ms | Shared hits / reads | Plan observation                                                                            |
| ------------------------------------------- | -----------: | ------------------: | ------------------------------------------------------------------------------------------- |
| Stable external identity                    |        0.069 |               3 / 0 | Exact partial unique `transaction_stable_external_key`, one match                           |
| Accepted optional history                   |        0.296 |              20 / 0 | Ordered execution/observation lookups to the first fee at history position 50               |
| Conflict hold                               |        0.099 |               9 / 0 | Scoped `observation_transaction_outcomes` and execution join                                |
| Trusted rejection hold                      |        0.077 |               9 / 0 | Scoped partial `observation_rejected_identity` and execution join                           |
| Canonical insert, 32 rows                   |        4.053 |             609 / 0 | Multi-value insert, scoped trigger and FK cost included, rollback-only plan                 |
| Published catalog, first 16                 |        0.970 |             242 / 9 | `transaction_tenant_date` supplies page order                                               |
| Accepted-observation import filter          |       51.780 |        69,392 / 663 | Plan probes observations for 10,400 canonicals before applying the page limit               |
| Published catalog, full overlap tenant      |        1.513 |             340 / 9 | Date index returns the first 16 directly among 103,999 canonicals                           |
| Accepted-import filter, full overlap tenant |      502.687 |     784,503 / 7,877 | Plan probes the observation index for all 103,999 canonicals before applying the page limit |
| Transaction evidence, 101 accepted          |       11.679 |           1,012 / 0 | Correlated value/provenance checks revisit some histories                                   |
| Source head                                 |        0.053 |               6 / 0 | Small execution scan and `normalization_unpublished_source` index-only check                |
| Due work                                    |        0.048 |               4 / 0 | Partial unpublished source index on this catalog                                            |
| Final aggregate, 99,999                     |       30.213 |           2,315 / 0 | Bitmap scan by scoped execution, returns one outcome group                                  |
| Parsing publication history                 |        0.022 |               2 / 0 | Two revisions through `import_parse_publications_scope`                                     |
| Historical source preview                   |        0.031 |               5 / 0 | Exact publication page through `import_rows_position_unique`                                |
| Source preview, offset 99,990               |      273.933 |           8 / 5,154 | Position index visited 99,999 rows for the final nine results                               |

The accepted-import and repeated history plans warrant larger selectivity and depth measurements. No schema/index change was made from these single plan shapes. PostgreSQL fault tests cover lock timeout and `40001` handling. Real migration locks are measured below. The audit database had zero recorded deadlocks and three temporary spills totaling 9,854,976 bytes in a cumulative sample. This counter spans mixed audit activity and does not provide a production wait distribution or deadlock rate.

## Shared queue and concurrency

Each worker configuration used four independent source heads across three organizations, one same-source follower, 1,000 rows per normalization execution, and concurrent 1,000-row parse and validation jobs on the same Redis queue. Records and reservations were isolated per configuration. Switched worker counts with Horizon's `simple` supervisor. Drain starts with the supervisor launch and ends at the first successful terminal oracle check. The harness prompted the ordinary PostgreSQL dispatcher for the newly unblocked follower. Recovery measurements below used the real minute cadence.

| Horizon workers | Drain s | Verified result                                                                     |
| --------------- | ------: | ----------------------------------------------------------------------------------- |
| 1               |  12.234 | 5,000 exact outcomes, five publication audits, parse published and validation Ready |
| 2               |   8.548 | Same outcome and source sequence order                                              |
| 4               |   9.747 | Same outcome and source sequence order                                              |

These are single observations, including worker startup on the shared machine. Four workers did not improve the two-worker sample. The first harness attempt staged an original on its fake fixture disk and got `evidence_missing` from Horizon. The results above come from a fresh rerun with the original on the same isolated private disk as the real worker.

## Recovery with the minute scheduler

PostgreSQL state was inspected from an independent connection during worker stops. SIGKILL was sent to the isolated Horizon process after each marker. The real scheduler and lease times progressed without advancing clocks. Every completed run had the exact expected outcome count and one successful publication audit.

| Interruption                                             | Durable state at interruption                                   |           Replacement claim s |                                                         Publication s |
| -------------------------------------------------------- | --------------------------------------------------------------- | ----------------------------: | --------------------------------------------------------------------: |
| Redis delivery removed after durable admission           | Pending, zero outcomes                                          |                       106.639 |                                                               106.708 |
| Worker stopped after claim                               | Zero outcomes or publication audits                             |                   **218.270** |                                                               218.350 |
| Worker stopped inside first page transaction             | Zero outcomes or publication audits                             |                   **217.800** |                                                               217.864 |
| Worker stopped after first page commit                   | 32 committed outcomes, zero visible                             |                       156.763 |                                                               156.847 |
| Worker stopped during publication                        | 21 committed outcomes, zero visible and zero publication audits |                       156.213 |                                                               156.271 |
| Worker stopped after publication, before acknowledgement | 23 visible outcomes and one audit                               | No replacement claim required |              Published 1.290 s before termination. Final counts held. |
| Admission while Redis stopped, then Redis restart        | Pending, zero outcomes                                          |          Not separately timed | 130.234 s after restoration, which was within one second of admission |

Two no-progress cases missed the 180-second replacement-claim target. The scheduler first noticed an expired claim, recorded the 15-second backoff, then waited for the next minute tick to find it due. Committed-progress cases avoided the no-progress backoff and finished within the target in this drill. Phase 3.6.1 repeated both vulnerable boundaries and the later 30-second backoff with the new cadence. [Ten-second sweep results](PHASE-3.6.1-RECOVERY.md#recovery-results)

## Populated migration rehearsal

Executably reconstructed the pre-publication application at `1bc1947`, applied its migrations and populated 38 batches, 110,899 rows, 38 validations, 306 audits and a 25-row published normalization. The original fingerprints of source rows, validations, audits, executions, canonicals and observations matched after applying both migrations. A projection of the original batch columns matched all 38 batch fingerprints after the new nullable fields were added. Publication row counts reconciled to all 110,899 rows. Scoped constraints were validated and the partial reprocessing audit index allocated 8 KiB. Source row heap and index allocation was 41.30 MB and 18.07 MB before and after. The test did not populate substantial historical reprocessing audit volume before creating that index.

A separate session held `ROW SHARE` on `import_batches` for two seconds during each migration. Both waited for `ACCESS EXCLUSIVE`. Reported process times including deliberate contention and boot were 1.76 s for publication and 1.75 s for reprocessing. WAL deltas were 531,000 and 73,160 bytes. PostgreSQL reported zero temporary spill bytes during these runs. Publication backfill timings include the migration transaction and deliberate contention. This sample establishes a write-fence requirement and does not size the production maintenance window.
