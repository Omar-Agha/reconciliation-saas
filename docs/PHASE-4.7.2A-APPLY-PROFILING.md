# Phase 4.7.2A Apply profiling

Apply was 32.841 seconds in the Phase 4.7.1 10,000 A sample and 245.313 seconds, about 36%, at maximum volume. Production Apply is the same implementation in both benchmark arms. This checkpoint measures it separately from experimental finding insertion. [Historical Apply profile](PHASE-4.7.1-PERFORMANCE-BASELINE.md#apply-and-candidate-search)

## One authoritative page

| Operation                       | Path and authority                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Authority and locks             | `RunAuthority::forApply` verifies current organization, actor and exact execution membership, locks both source rows in ascending order, takes the purpose lock, reads its live revision, and checks the run and execution row. Transaction owns the page and current claim until commit. [Run authority](../app/Modules/Reconciliation/Runs/RunAuthority.php#L56)                                                                                                                                                                        |
| Proposal hydration              | `ProposalPage::read` traverses the 32-position left interval and uses a lateral keyed lookup for each reciprocal proof, captured input and original catalog. PHP verifies the exact Money pair under the pinned policy. [Proposal hydration](../app/Modules/Reconciliation/Financial/ProposalPage.php#L25)                                                                                                                                                                                                                                |
| Current evidence and allocation | `CurrentMatchEvidence::check` captures both current cutoffs under the source locks and projects all participant references and holds in one bounded read. `ClaimHistory::activeMatches` uses one scoped batch against the active-claim predicate. A rejected live proposal still advances its scoped disposition. [Evidence](../app/Modules/Transactions/Queries/CurrentMatchEvidence.php#L29) · [Claim lookup](../app/Modules/Reconciliation/Runs/ClaimHistory.php)                                                                      |
| Authoritative writes            | `CommitDecisions::accept` inserts a batch of matches and then full claims for their exact pair sides, advances the locked revision once by the accepted count and uses batched audit insertion. `CommitDecisions::write` updates proposal dispositions. The run update checks the exact prefix and the expected order of newly opened revisions. [Write path](../app/Modules/Reconciliation/Financial/CommitDecisions.php#L28) · [Financial migration](../database/migrations/2026_12_12_001600_commit_reconciliation_decisions.php#L418) |
| Deferred and commit             | Match checks prove two full claims, revision, checkpoint and audit. Other deferred checks verify disposed proposals, actor/audit target identities and current lease ownership. Commit also covers WAL flush and connection overhead. [Deferred match enforcement](../database/migrations/2026_12_12_001600_commit_reconciliation_decisions.php#L233) · [Execution commit fence](../database/migrations/2026_12_12_001700_queue_reconciliation_runs.php#L179)                                                                             |

The ordinary Apply page already batches business reads and writes. There are approximately 32 top-level client statements including fencing, timeout setup, authority reads and refresh. Nested trigger statements are additional database work and can repeat indexed probes per match, participant or finding. Audit batching, lock order, captured/live semantics, claims and revision are fixed in this checkpoint.

## Measurement mechanics

`replay-apply.php` uses a fixture with 131 published pairs in the disposable catalog. At cursor 0 and 96 it opens an outer rollback-only transaction, executes the actual Apply page and explicitly checks deferred constraints at the end. Eight samples per cursor measure PHP action/client SQL separately from `SET CONSTRAINTS`. One additional profiled replay at each position runs EXPLAIN ANALYZE, BUFFERS, WAL and SETTINGS on each selected real statement inside a nested rollback. The subsequent real execution still owns its generated IDs and proper write order. Each diagnostic outer transaction rolls back. The remaining durable accepted rows are only those from explicitly advanced prefix pages used to reach the deep sample. [Apply replay](../tests/Profiling/Reconciliation/replay-apply.php)

Horizon profiles carry the original client listener and add the run, purpose and source row lock-result-to-commit window. Inside Apply, the current reference/hold read follows source locking, and the purpose snapshot follows its own lock. The profile distinguishes elapsed PHP/query round trips, immediate trigger time, explicit deferred checks and live commit tail. The rollback-only replay excludes the durable COMMIT flush. Comparing the two time windows bounds the costs and leaves exact per-transaction WAL sync latency unmeasured.

## Results and 4.7.2B candidate

### Controlled page replay

Eight unprofiled page actions per position issued 31 SQL statements each. The live worker adds its own transaction/isolation and claim work. Client action and deferred elapsed times are measured separately.

| Position               | Actions median / p95 ms | Deferred checks median / p95 ms | Proposal median client ms | Live evidence median client ms | Match insert median client ms |
| ---------------------- | ----------------------: | ------------------------------: | ------------------------: | -----------------------------: | ----------------------------: |
| Early, positions 1–32  |         80.993 / 86.735 |                   7.159 / 7.490 |                     6.740 |                          3.825 |                        15.215 |
| Deep, positions 97–128 |         79.025 / 95.303 |                   6.832 / 7.621 |                     5.400 |                          3.875 |                        13.555 |

One additional EXPLAIN sample per position profiled equivalent 32-match writes. Durations below are PostgreSQL server time. The immediate trigger time is included in the containing statement. Explicit deferred checks above and live COMMIT below have separate measurement boundaries.

| Operation                 | Early / deep PostgreSQL ms | Immediate evidence                                                                                                       |
| ------------------------- | -------------------------: | ------------------------------------------------------------------------------------------------------------------------ |
| Proposal hydration        |              5.480 / 3.410 | Top estimate 2 rows, 64 actual. 22,869 / 12,665 shared hits, no reads.                                                   |
| Hold/reference projection |              1.571 / 1.665 | 960 shared hits per page, no reads.                                                                                      |
| Active allocation         |              0.040 / 0.043 | 5 / 8 shared hits.                                                                                                       |
| Match insert              |            14.000 / 12.046 | `reconciliation_match_facts` consumed 10.032 / 8.476 ms over 32 calls; 23,658 / 13,569 shared hits across the statement. |
| Full claim insert         |              4.417 / 4.336 | `reconciliation_claim_facts` consumed 1.590 / 1.571 ms on 64 calls.                                                      |
| Purpose revision          |              0.073 / 0.085 | One purpose guard call, 0.038 / 0.041 ms.                                                                                |
| Audit insert              |              0.989 / 0.979 | Batched audit rows, with target enforcement at the deferred boundary.                                                    |
| Disposition update        |              2.909 / 2.910 | `reconciliation_finding_disposition` consumed 1.832 ms in each page over 32 calls.                                       |
| Checkpoint update         |              0.662 / 0.798 | Financial-progression guard 0.335 / 0.458 ms, plus execution fence.                                                      |

### Next measured candidate

Instrument the deferred acceptance proof first in 4.7.2B. In the first 10,000 pair, the unchanged `require_reconciliation_financial_commit` predicate took 37.738 s in A and 2.676 s in B across the same 8,526 matches. A and B both produced the same matches, claims, finding dispositions and audits. Apply took 62.068 s in A and 25.178 s in B. Most of that difference is outside the changed Search trigger. Compile plans for the two-claim count, exact checked finding and audit witness in the deferred context, and capture any broad repeated scans before attempting changes. The second 10,000 pair measured 35.034 s and 37.843 s for the same 8,526 deferred predicate calls. Both maximum runs selected cheaper paths in aggregate, with 3.085 s and 3.147 s over 85,263 checks. This establishes large runtime variation in the unchanged proof. The experimental Search trigger is neither the source nor a guaranteed fix for that Apply timing variation. [Deferred predicate](../database/migrations/2026_12_12_001600_commit_reconciliation_decisions.php#L233)

A second concrete candidate is the reciprocal finding lookup in [ProposalPage::read](../app/Modules/Reconciliation/Financial/ProposalPage.php#L25). The position index is useful for the first CTE, which reads the next 32 left positions. The _inner_ lateral finding query also chose that index in both diagnostic samples, using only organization and run as its index condition. PostgreSQL then filtered each run's findings by transaction ID. Each of the 64 endpoint loops removed about 261 rows to return one. The inner lookup alone consumed 22,480 of 22,869 shared hits on the early sample and 12,410 of 12,665 on the deep sample. The captured-input sibling already uses the exact primary key. The planner's final estimate of 2 rows versus 64 actual makes repeated prefix scans look cheaper than they were.

Test an equivalent batch query for the same exact scoped findings keys and compare both populated-catalog and small isolated plans. Preserve bounded prefix selection, reciprocal stored proof, original catalog edition, lock order, and the fresh Transactions checks. Reassess the immediate match-facts trigger's similarly keyed lookups, which are the larger write-side cost in this profile. Fetch each guard's actual nested plan before changing it. Exact claim cardinality, purpose revisions, prior checkpoint and audit protection all retain their independent checks. The measured diagnostic plans establish a candidate for 4.7.2B, while isolated real-run data determines whether the plan recurs often enough to change end-to-end performance.

### Maximum-run Apply and deferred plans

| Maximum Apply metric                    |         A |         B |
| --------------------------------------- | --------: | --------: |
| Active time                             | 233.691 s | 230.813 s |
| Statements per ordinary page            |        32 |        32 |
| Client proposal reads                   |   7.757 s |   7.955 s |
| Client live eligibility/reference reads |  12.340 s |  12.720 s |
| Client active allocations               |   4.708 s |   4.362 s |
| Client match inserts                    |  22.466 s |  23.312 s |
| Client full-claim inserts               |  17.916 s |  18.303 s |
| Client purpose revision                 |   4.080 s |   4.017 s |
| Client audit insert                     |   7.948 s |   8.417 s |
| Client disposition                      |  11.701 s |  12.286 s |
| Client checkpoint                       |   8.161 s |   6.486 s |
| Source lock result to commit p95        | 89.343 ms | 74.251 ms |
| Commit tail p95                         | 27.787 ms | 14.919 ms |

The completed 100k clones retained an indexed finding witness and the partial financial audit index at revisions 1 and 80,000 in both custom and generic read-only plans. The generic composite witness checks ran in 0.100–0.142 ms, with each key expected to find one row. Custom sample elapsed was 0.316–3.044 ms, reflecting the first replay's colder buffers. These post-run replays did not recreate the in-flight 10,000 slowdown. Capture the inner PostgreSQL statement plans during the slow transaction before attributing that variation to a specific operator or proposing a guard change. [Deferred plan diagnostic](../tests/Profiling/Reconciliation/deferred-apply-plans.sql)

Keep the first 4.7.2B experiment narrow. Probe the deferred match predicate with actual in-flight catalogue statistics, using max and especially the reproducibly slow 10,000 case. In parallel at the analysis level, prototype an exact-key reciprocal proof read or plan correction against the demonstrated position-prefix scan. Scope any future write-path change to measured work and keep exact claims, revisions, fresh eligibility, locks and deferred enforcement.
