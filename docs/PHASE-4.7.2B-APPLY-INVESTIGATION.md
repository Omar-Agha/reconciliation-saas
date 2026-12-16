# Phase 4.7.2B Apply investigation

## Phase 4.7.2B.1 Apply profile

Approved baseline `e644068799c1685fc5c6d4430ac44dd134a5ff42`. The slow deferred check reproduced in live Apply. Its audit witness repeatedly scanned the accepting actor’s history. The reciprocal join prototype returned identical evidence and used the same exact-key access in the representative run. [Checkpoint](PHASE-4.7.2B-STATUS.md) · [Prior Apply evidence](PHASE-4.7.2A-APPLY-PROFILING.md)

## Deferred financial commit

`auto_explain` logged the actual PL/pgSQL `IF` expression at COMMIT with execution, node timing, and buffer counts. At a 1 ms capture threshold, 2,883 calls in the first traced run used a parameterized plan with `audit_events_actor_user_id_created_at_index`. The audit node consumed **25.767 of 25.945 seconds** in those calls. It found one matching row per call, filtered a median of 2,617 rows and up to 4,058, and hit 483,241 shared buffers with zero shared reads. The estimated output was one row and the audit node had total estimated cost 8.18 throughout that interval. Examples from the same backend show the cost growing as the actor’s history grew.

| Audit node example      | Rows filtered | Shared hits | Audit ms |
| ----------------------- | ------------: | ----------: | -------: |
| First logged slow call  |         1,176 |          75 |    3.909 |
| Middle logged slow call |         2,617 |         168 |    9.437 |
| Last logged slow call   |         4,058 |         259 |   13.771 |

The audit scan indexed `actor_user_id` and filtered organization, action, target ID and type, and JSON containment after retrieving candidates. The other three witnesses in the first slow call took 0.015 ms for the two-claim count, 0.009 ms for purpose revision, and 0.023 ms for the checkpoint join. The count used `reconciliation_match_participants_pkey`, the revision used `reconciliation_purposes_pkey`, and the checkpoint used `reconciliation_run_findings_pkey` and a one-row run scan. The complete predicate accumulated 28.452 s over 8,526 calls according to nested statement statistics. The completed clone used `reconciliation_financial_audit_unique` for both forced custom and forced generic read-only plans at revision 4,000. [Acceptance predicate and indexes](../database/migrations/2026_12_12_001600_commit_reconciliation_decisions.php#L233)

The second trace sampled the actual COMMIT on the same backend across a natural `AUTOANALYZE`. At Apply position 4,096, `audit_events` had no column statistics, `reltuples = -1`, and 3,378 estimated live rows in the activity counters. At position 5,120, auto-analyze had recorded 3,822 tuples across 241 pages. The statistics showed that one actor accounted for 99.84% of rows and `target_id` was almost unique. The backend’s last logged actor-index plan ended 107 ms after the recorded auto-analyze time. Its first logged exact-index plan followed 200 ms later. The median audit node time among logged calls was 10.565 ms on the actor index (2,713 calls) and 0.017 ms on the exact index (306 calls), with zero rows filtered and three shared hits per exact probe. Sampling and the duration threshold determine these counts.

Plan choice and repeated scans explain the slow run. Both in-flight paths were parameterized. A fresh read-only plan already chose the exact audit index at the 2,048-position sample while the worker still reused the actor plan and the catalog still showed no auto-analyze. The observed sequence supports stale cached estimates and their refresh as the explanation for the switch. It leaves the precise contribution of plan-cache invalidation versus updated relation and column estimates unresolved for historical runs. The hot-cache evidence attributes the slow work to SQL execution. The uninstrumented run confirms the size of the cost independently of auto-explain timing and logging.

The audit candidate narrows the witness SQL inside the existing deferred boundary. A materialized subquery retrieves the audit event by `(organization_id, action, target_id)` before checking actor, entity type and every metadata field. The existing partial unique index covers that exact key for the literal match action. The subquery therefore exposes at most one row to the outer filters even if PostgreSQL’s access path varies. The test utility evaluates this structure in read-only SQL with both forced plan modes. [Read-only deferred replay](../tests/Profiling/Reconciliation/deferred-apply-plans.sql)

The baseline and materialized proof both returned `false` for the rejection predicate at four in-flight checkpoints. At the first sample, the forced generic baseline took 6.709 ms and filtered 270 rows through the actor index. The materialized proof took 2.271 ms but still filtered 276 rows through the organization index before testing metadata on one row. The three later samples used the exact audit index in both variants and took 0.105–0.238 ms for baseline and 0.123–0.384 ms for the materialized proof under forced generic plans. These are individual samples from newly prepared statements against committed witnesses during Apply. The experiment bounds metadata evaluation but leaves exact index selection and end-to-end benefit under stale worker plans unverified.

## Reciprocal proof hydration

The prototype changes only the findings lateral subquery to a join on the same unique `(organization_id, run_id, transaction_id)` key. Inner-join semantics preserve missing endpoints, output fields and ordered rows. The bounded left-position read, captured-input and catalog reads, PHP proof evaluation and live eligibility path all use the existing code. The replacement is loaded only into an isolated runtime from the diagnostic utility. [Baseline query](../app/Modules/Reconciliation/Financial/ProposalPage.php#L25) · [Prototype transformer](../tests/Profiling/Reconciliation/reciprocal-lookup.php)

The initial 10,000-record run selected the position index for the left interval and the primary key for the inner findings lookup. On a completed clone, twelve alternating measurements per page followed one warm-up pair. Every pair returned byte-identical ordered endpoint rows. Each arm used the same shared hit count for each sampled page.

| Proposal page | Endpoint rows | Baseline / candidate client median ms | Baseline / candidate shared hits |
| ------------- | ------------: | ------------------------------------: | -------------------------------: |
| 1             |            50 |                           2.48 / 2.52 |                        320 / 320 |
| 8             |            46 |                           2.26 / 2.43 |                        300 / 300 |
| 100           |            60 |                           2.25 / 2.20 |                        373 / 373 |

| Clean 10,000-record comparison  | Baseline | Plain join | Bounded batch |
| ------------------------------- | -------: | ---------: | ------------: |
| Proposal server time, 313 pages |  0.153 s |    0.179 s |       0.176 s |
| Proposal shared hits            |  110,224 |    104,615 |        62,460 |
| Proposal client time, 313 pages |  0.836 s |    0.990 s |       0.971 s |
| Deferred predicate, 8,526 calls | 35.006 s |   41.418 s |      34.691 s |
| Apply transaction time          | 60.990 s |   72.200 s |      63.995 s |

Total Apply time includes the varying deferred audit check. The bounded batch reduced shared hits by 43% in the live comparison. Neither candidate improved representative proposal timing across the controlled and live samples.

The 131-pair replay reproduced the historical baseline scan. Each of 64 endpoint lookups filtered 261 run rows on both positions. The plain join scanned the same 262 findings 32 times and then removed 16,704 endpoint combinations at the join filter. Its early/deep client medians rose from 4.321/4.993 ms to 6.716/7.814 ms.

The batch alternative materializes a proof set using the page’s fixed run scope and at most 64 endpoint IDs, then joins back to the original ordered endpoints. In three 10,000-record snapshot samples its plans used 173–207 shared hits versus 298–373 for baseline. Client medians were 3.417–3.531 ms versus 3.026–3.289 ms. A later same-transaction small replay used the exact primary key on the baseline and one sequential scan or primary-key scan on the batch, using 215/210 shared hits versus 443/449. The small comparison therefore leaves batch latency against the historical repeated prefix scan unmeasured. Every ordered output row matched. [Batch and join variants](../tests/Profiling/Reconciliation/reciprocal-lookup.php)

All three clean arms passed the independent accounting oracle and produced identical keyed digests across 14 durable relations, including input and finding evidence, committed decisions, claims, revisions, audit and the report. Both originals matched the registered byte sizes and SHA-256 in each arm. The expected 8,526 exact matches opened 17,052 full claims and revisions 1–8,526, with zero wrong pairs and one run-completion audit. The digest utility names its exclusions for operational counters and wall timestamps. [Durable digest utility](../tests/Profiling/Reconciliation/durable-digests.py)

Baseline, plain join and bounded batch each passed 38 focused PostgreSQL tests with 385 assertions. The authoritative Apply, financial concurrency and background execution suites cover malformed and incomplete financial writes, per-write rollback, current eligibility, same-purpose serialization, member authority and lease expiry at commit. The audit SQL prototype ran only as a read-only replay. Its integration with the deferred trigger belongs to review.

## Method and evidence

The fixture uses 10,000 records per source with the established reference distribution. Each Horizon arm cloned the same admitted database and started from fresh isolated queue and private storage paths. PostgreSQL 18.7 used its ordinary durability settings and `pg_stat_statements.track=all`. Redis was 8.12.0 and PHP was 8.5.12 with Xdebug off and the existing 128 MiB benchmark cap. The Apple Silicon Docker VM had three virtual CPUs and about 2.84 GiB memory. Runs were sequential. Each clean candidate changed only the reciprocal lookup. Separate baseline runs captured nested plans. [Fixture and controller](../tests/Profiling/Reconciliation/reference.php) · [Historical setup](PHASE-4.7.1-PERFORMANCE-BASELINE.md#reproduce)

For reproduction, use fresh services labelled `reconciliation.checkpoint=472b1` and the existing isolated environment. Prepare the 10,000-record template with `reference.php 10000`. Launch `measure.py --dispatch-now` against a fresh clone per arm. Pass `--exact-reciprocal` for the plain join or `--batch-reciprocal` for the bounded batch. Enable `auto_explain` through `PGOPTIONS` only on a separate baseline clone, with nested statements, actual timing, buffers, verbose JSON plans and a 1 ms threshold. The targeted trace used 2 ms and `AUDIT472B_TRACE_COMMIT=1` to also sample fast checks and audit statistics during Apply. Use the captured `worker.jsonl` with `compare-reciprocal.php` for the same-snapshot comparison. For a small rollback-only Apply comparison, use `replay-apply.php --compare-batch`. [Deferred log summary utility](../tests/Profiling/Reconciliation/deferred-apply-log.py) · [Reciprocal comparison utility](../tests/Profiling/Reconciliation/compare-reciprocal.php)

The private desktop evidence folder `apply-472b1.DoRz2n` retains raw plans, statement statistics, Horizon and transaction traces, read-only replay samples, digest comparisons, command output streams and exit statuses. `baseline-capture` and `baseline-traced` hold the two nested captures. The uninstrumented runs are `baseline-clean`, `reciprocal-clean` and `reciprocal-batch-clean`. The `small-` directories hold the 131-pair diagnostics and the `pest-` directories hold focused integrity checks. The first sandboxed migration attempt could not open the isolated loopback socket. It succeeded with local Docker access. A batch read-only replay initially used a path absent from the controller runtime and passed on retry with the diagnostic’s absolute path.

## Phase 4.7.2B.1 architectural review

Prioritize the deferred audit witness alone. The read-only materialized form is a starting point for the next checkpoint. Require an actual worker COMMIT comparison that covers the no-statistics and analyzed states. Verify the three-field exact audit access, complete actor/type/metadata validation and failure rollback. Retain the same per-match deferred enforcement, exact claims, purpose revision and finding checkpoint proofs. The existing unique index supplies the intended lookup. Avoid a migration that adds indexes, a worker planner override, or an Apply-specific statistics refresh on the current evidence.

Defer reciprocal production changes. The plain join makes the small-catalog path worse. The bounded batch uses fewer shared buffers and did not demonstrate a representative timing gain. Keep the bounded prefix, tenant authority, lock order, fresh eligibility and all authoritative writes in their present paths during the audit-witness checkpoint.

Maximum-volume benchmarks and full regression suites remain qualification gates. This checkpoint ends at architectural review. [Phase 4.7 checkpoints](PHASE-4.7-ROADMAP.md) · [Commercial gates](PHASE-4-ROADMAP.md#retained-commercial-gates)

## Phase 4.7.2B.2 deferred audit witness

Approved baseline `3a8bca820f26d33f2e69ab20b1a054d137da84ce`. Controlled replays compare actual PostgreSQL COMMITs with the original deferred constraint and one candidate at a time. The selected candidate replans only the audit query for each match. It retains the original exact equality and actor, entity type and JSON containment tests. The other three proofs still use their static SQL. [Commit replay](../tests/Profiling/Reconciliation/replay-audit-witness.php) · [Candidate SQL](../tests/Profiling/Reconciliation/audit-witness-replanned.sql)

### Controlled COMMIT replay

Each arm used a fresh synthetic 192-pair Apply fixture with six real 32-decision page commits on the same connection. Four pages used growing same-actor and same-organization history of 0, 1,000, 4,000 and 8,000 synthetic audit rows. The missing arm had no audit catalog statistics. The stale arm used statistics collected with 21 rows. An explicit `ANALYZE audit_events` on the disposable fixture recorded 8,149 rows before the final two refreshed commits. The measurement starts just before COMMIT, after the normal page writes and history inserts. Nested plans come from `auto_explain`, which adds overhead to both arms.

| Statistics at 8,000 history rows        | Baseline / candidate audit access | Baseline / candidate max rows filtered | Baseline / candidate audit hits across 32 calls | Baseline / candidate audit node median ms | Baseline / candidate COMMIT ms |
| --------------------------------------- | --------------------------------- | -------------------------------------: | ----------------------------------------------: | ----------------------------------------: | -----------------------------: |
| Missing                                 | Actor index / exact index         |                              8,142 / 0 |                                     12,382 / 64 |                             1.025 / 0.012 |                51.850 / 22.500 |
| Stale                                   | Sequential scan / exact index     |                              4,148 / 0 |                                      6,110 / 64 |                             0.629 / 0.016 |                40.665 / 32.344 |
| Refreshed, two pages per starting state | Exact index / exact index         |                                  0 / 0 |                                96 / 96 per page |                 0.011–0.012 / 0.012–0.014 |  15.092–16.372 / 23.652–31.463 |

The materialized exact-key query used the organization index with missing statistics and removed up to 8,148 rows per call. The cached ordered lookup used the exact index with missing statistics and retained a sequential scan with stale statistics. Its stale scan filtered up to 8,148 rows. Replanning the ordered and equality forms both bounded access at 1,000–8,000 rows. The equality form retained the original audit SQL without adding an ordering or range condition. Its only broad plan in the controlled replay was the initial stale-statistics page, where no synthetic history existed and at most 52 rows were filtered. The refreshed replay shows the CPU cost of per-match planning when the baseline already has a good plan. [Prototype variants](../tests/Profiling/Reconciliation/audit-witness-prototype.php)

### Paired 10,000-record Horizon run

Both arms started from physical clones of one admitted reference fixture, used PostgreSQL 18.7 and the existing worker configuration, and ran sequentially with the same nested plan capture settings. The controller sampled submillisecond plans at selected Apply commits and otherwise logged statements taking at least 2 ms. The baseline’s 2,781 logged actor-index calls had a median audit node time of 8.737 ms, up to 3,997 rows filtered and 464,469 audit buffer hits. The candidate logged 26 early actor-index calls with a median of 0.094 ms and a maximum of 403 rows filtered. Its 523 other captured probes used `reconciliation_financial_audit_unique`, filtered zero rows and had a 0.016 ms median. The candidate still had missing audit statistics at Apply position 9,728 with an estimated 8,148 live audit rows. The observed improvement comes from preventing a small-table choice from persisting through growth. This replay still permits inexpensive broad plans early.

| Metric                                      |   Baseline | Replanned exact witness |
| ------------------------------------------- | ---------: | ----------------------: |
| Apply transaction time                      |   63.764 s |                40.686 s |
| Apply p95 COMMIT tail                       | 485.764 ms |               51.243 ms |
| Deferred check SQL execution, 8,526 matches |   31.186 s |                 0.485 s |
| Deferred check shared-buffer hits           |    610,223 |                 125,988 |
| Whole run active time                       |  137.969 s |               117.685 s |

The candidate SQL figures combine the unchanged proof statement and the separate audit statement. They measure executor work. The Apply and COMMIT figures include the per-call planning overhead, other deferred constraints and profiler costs. This is one instrumented pair. The whole run remains above the 61-second qualification target.

Both arms passed the independent accounting oracle and matched all 14 durable relation digests and both original files. Each committed 8,526 exact matches, 17,052 full claims, contiguous purpose revisions through 8,526, and one completion audit. [Accounting controller](../tests/Profiling/Reconciliation/measure.py) · [Durable digest utility](../tests/Profiling/Reconciliation/durable-digests.py)

### Commit integrity

A guarded diagnostic altered only the second audit insert on a two-match Apply page. Baseline and selected candidate each rejected 16 cases at COMMIT with the financial commit predicate’s SQLSTATE `23514` and its own exception message. The cases covered a missing event, wrong actor, organization, action, target, type and allocation revision, and the absence of each of the nine required metadata fields. Both decisions and all four claims were present inside the transaction before COMMIT. After each failure, the full snapshots of matches, claims, purposes, findings, runs, executions and audit events matched their pre-test state. A subsequent valid retry committed exactly two matches, four claims and two acceptance audit events. [Invalid-witness diagnostic](../tests/Profiling/Reconciliation/audit-witness-integrity.php)

Baseline and candidate each passed 38 focused PostgreSQL tests with 385 assertions across authoritative Apply, financial concurrency and background execution. These include stale execution authority, concurrent same-purpose claims and a lease expiring after financial writes. The candidate ran through the ordinary migration-driven Pest fixtures in an isolated runtime. [Prototype test provider](../tests/Profiling/Reconciliation/AuditWitnessPrototypeProvider.php)

Moving the audit witness to its own statement keeps both reads inside the same deferred trigger and transaction. The new match is visible to the writing transaction. The existing deferred target check prevents a concurrent transaction from committing the corresponding audit before it can see the match. The existing partial unique key and audit immutability prevent a second or replaced witness. Claims, purpose revision and checkpoint retain their original proof and lock boundaries. [Audit target and immutability enforcement](../database/migrations/2026_12_12_001600_commit_reconciliation_decisions.php#L342)

### Proposed migration for review

Use a transactional `CREATE OR REPLACE FUNCTION` for `require_reconciliation_financial_commit` with the measured SQL as `up()` and the exact original function body as `down()`. The disposable clone rehearsal confirmed the same trigger attachment, function OID and deferrability on both sides. Restoring the original body matched the installed baseline definition and retained all 14 durable relation digests. The proposal lives in profiling SQL, outside the Laravel migration path. Approval should consider the measured refreshed-statistics planning cost and the remaining release qualification and deployment gates. [Forward SQL](../tests/Profiling/Reconciliation/audit-witness-replanned.sql) · [Rollback definition generator](../tests/Profiling/Reconciliation/audit-witness-prototype.php)

### Evidence and reproduction

The Phase 4.7.2B.2 artifacts are in the private desktop folder `apply-472b2.D0dPBa`. `controlled-matrix.jsonl` maps all 60 controlled COMMITs to their plans. The per-run folders retain raw PostgreSQL JSON logs, statement statistics, transaction timings, accounting checks, digests and command status. Use fresh services labelled `reconciliation.checkpoint=472b2`, configure the disposable environment from Phase 4.7.1 and enable nested `auto_explain` for the diagnostic sessions. Run `replay-audit-witness.php <variant> <missing|stale>` and `audit-witness-integrity.php <variant>` against fresh migrated fixtures. The Horizon arms clone one admitted `reference.php 10000` seed and use the existing `measure.py --dispatch-now` controller with the same commit sampling. [Isolated environment](PHASE-4.7.1-PERFORMANCE-BASELINE.md#reproduce) · [Nested log summarizer](../tests/Profiling/Reconciliation/deferred-apply-log.py)

The first equality-replan attempt stopped in the SQL generator because its indentation check failed. Reusing the scratch runtime for that retry created extra checkout symlinks. Those links were removed and subsequent runtime setup required a fresh directory. The first integrity launcher stopped on a shell parse error before starting the checks. The corrected run produced the negative case logs for both arms.
