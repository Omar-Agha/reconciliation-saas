# Phase 4.7.2B.1 Apply investigation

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

## Architectural review

Prioritize the deferred audit witness alone. The read-only materialized form is a starting point for the next checkpoint. Require an actual worker COMMIT comparison that covers the no-statistics and analyzed states. Verify the three-field exact audit access, complete actor/type/metadata validation and failure rollback. Retain the same per-match deferred enforcement, exact claims, purpose revision and finding checkpoint proofs. The existing unique index supplies the intended lookup. Avoid a migration that adds indexes, a worker planner override, or an Apply-specific statistics refresh on the current evidence.

Defer reciprocal production changes. The plain join makes the small-catalog path worse. The bounded batch uses fewer shared buffers and did not demonstrate a representative timing gain. Keep the bounded prefix, tenant authority, lock order, fresh eligibility and all authoritative writes in their present paths during the audit-witness checkpoint.

Maximum-volume benchmarks and full regression suites remain qualification gates. This checkpoint ends at architectural review. [Phase 4.7 checkpoints](PHASE-4.7-ROADMAP.md) · [Commercial gates](PHASE-4-ROADMAP.md#retained-commercial-gates)
