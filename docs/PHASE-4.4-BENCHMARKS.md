# Phase 4.4 benchmarks

## Method and workloads

The development checks used PostgreSQL 18.7 in local Docker on macOS arm64 with PHP 8.5.12 at 128 MiB. Each workload used a disposable PostgreSQL instance and its own private test evidence root. The 1,000 and 10,000 fixtures used ordinary normalization and two stable-identified USD sources across four civil days. Roughly 10% of canonicals had no counterpart reference, and around one in 19 reference pairs had unequal primary amounts. After evaluation, an independent publication introduced a mixture of canonical conflicts and alternate accepted references on the right. The pipeline used the actual admission, input load, search, evaluation, Apply and Finalize actions. The elapsed totals exclude fixture preparation, explicit ANALYZE, EXPLAIN and that independent publication.

These initial timings overlap other local Phase 4.4 fixture and regression work and include no deliberately held database locks. The 1,000 repeat uses an equivalent new pair in the populated catalog. These initial measurements used the exclusive purpose FOR UPDATE lock. The final implementation uses FOR NO KEY UPDATE, which retains the conflict with same-purpose Apply and admission. SQL counts are Laravel statement events per page and exclude PostgreSQL trigger statements. The final report call includes publication. The last SQL event to return includes deferred checks, database commit and PHP return handling.

## End-to-end and financial stage timings

| Published per source | Admission s | Load s | Search and evaluate s | Apply s | Finalize s | Total s | Target s | Remaining s |
| -------------------- | ----------: | -----: | --------------------: | ------: | ---------: | ------: | -------: | ----------: |
| 1,000                |       0.039 |  0.686 |                 2.382 |   3.424 |      0.457 |   6.987 |       12 |       5.013 |
| 10,000               |       0.034 |  7.267 |                29.700 |  28.539 |      4.511 |  70.051 |       61 |      -9.051 |
| 1,000 repeat         |       0.074 |  1.210 |                 4.206 |   6.550 |      1.222 |  13.261 |       12 |      -1.261 |

| Workload     | Accepted matches | Withheld for eligibility | Withheld for reference | Apply matches/s | Apply claims/s | Apply page p50 / p95 / max ms | Finalize page p50 / p95 / max ms | Final seal ms |
| ------------ | ---------------: | -----------------------: | ---------------------: | --------------: | -------------: | ----------------------------: | -------------------------------: | ------------: |
| 1,000        |              805 |                       24 |                     24 |           236.2 |          472.5 |    99.809 / 180.590 / 199.455 |         13.245 / 18.040 / 20.033 |        16.746 |
| 10,000       |            8,431 |                       48 |                     47 |           297.7 |          595.4 |    87.367 / 117.535 / 575.847 |        12.622 / 20.205 / 173.569 |        15.338 |
| 1,000 repeat |              805 |                       24 |                     24 |           123.3 |          246.7 |   124.517 / 663.704 / 950.733 |       25.970 / 117.862 / 183.911 |       117.869 |

The ordinary Apply page was 27 statements across these workloads, including fresh authority, both source locks, proposals, evidence, current allocation, bulk matches and claims, revision mutation, audit, disposition and checkpoint. Finalize pages were eight statements and the final seal used nine. There is one financial authority check per page and one batch query for each kind of live evidence. The 10,000 test ran 313 Apply pages and 314 report pages.

| Apply page operation                       | 1,000 SQL p95 ms | 10,000 SQL p95 ms | 1,000 repeat SQL p95 ms |
| ------------------------------------------ | ---------------: | ----------------: | ----------------------: |
| Source locks                               |            2.030 |             2.670 |                   4.470 |
| Rehydrated reciprocal proposals            |            6.120 |             5.020 |                 180.580 |
| Current eligibility and required reference |            9.410 |             6.860 |                  39.190 |
| Current active claim lookup                |            2.640 |             5.100 |                   9.140 |
| Match insert                               |           10.560 |            13.410 |                  38.750 |
| Full claim insert                          |            8.220 |            11.810 |                  23.150 |
| Purpose revision mutation                  |            1.920 |             3.050 |                  10.800 |
| Decision audit insert                      |            4.550 |             4.990 |                  23.040 |
| Proposal disposition update                |           11.230 |             7.040 |                  58.580 |
| Apply checkpoint                           |            4.770 |             3.690 |                  12.800 |
| Last SQL event to return                   |           93.824 |            35.630 |                  28.367 |

## Indexed reads and storage

These EXPLAIN ANALYZE BUFFERS samples reran selected read statements on the already published fixture. The executed Apply queries still ran under the prescribed source and purpose locks.

| Workload     | Query                        | Server ms | Shared hits | Shared reads |
| ------------ | ---------------------------- | --------: | ----------: | -----------: |
| 1,000        | Historical availability page |     0.221 |         224 |            0 |
| 1,000        | Reciprocal proof page        |     0.240 |         132 |            0 |
| 1,000        | Current participant evidence |     1.163 |         600 |            0 |
| 1,000        | Active allocation page       |     0.237 |          36 |            0 |
| 10,000       | Historical availability page |     0.260 |         284 |            0 |
| 10,000       | Reciprocal proof page        |     0.305 |         261 |            0 |
| 10,000       | Current participant evidence |     1.337 |         600 |            0 |
| 10,000       | Active allocation page       |     3.960 |         362 |            0 |
| 1,000 repeat | Historical availability page |     0.678 |         334 |            0 |
| 1,000 repeat | Reciprocal proof page        |    23.442 |      42,138 |            0 |
| 1,000 repeat | Current participant evidence |     2.012 |         600 |            0 |
| 1,000 repeat | Active allocation page       |     0.544 |          38 |            0 |

Historical availability used the purpose key and scoped claim-history index. The reciprocal proof page used finding position and identity keys and the captured input key. Live evidence used the scoped canonical key, the observation-by-transaction index, and the trusted-key rejection index. The current allocation query by canonical IDs was free to choose the partial active-claim index or a small scoped access path on the populated catalog. Any chosen path retains the same active-purpose predicate and PostgreSQL's partial unique index remains the write guard.

| Workload     | Match heap / indexes MiB | Claim heap / indexes MiB | Finding heap / indexes MiB | Audit heap / indexes MiB | WAL MiB | PHP allocated peak MiB | Process peak RSS MiB |
| ------------ | -----------------------: | -----------------------: | -------------------------: | -----------------------: | ------: | ---------------------: | -------------------: |
| 1,000        |              0.17 / 0.27 |              0.21 / 0.42 |                0.44 / 0.00 |              0.40 / 0.12 |    3.26 |                   69.5 |                 77.4 |
| 10,000       |              1.78 / 2.23 |              2.16 / 4.23 |                4.41 / 0.05 |              4.17 / 1.33 |   34.05 |                   73.5 |                 77.4 |
| 1,000 repeat |              0.17 / 0.21 |              0.21 / 0.38 |                0.00 / 0.00 |              0.42 / 0.10 |    3.26 |                   73.5 |                 77.4 |

Growth and WAL were measured from entering Apply through publishing the report. The WAL insert LSN difference includes internal work within that dedicated benchmark instance. Reused relation pages can produce small file growth on a populated catalog. RSS includes fixture preparation and is a process high-water.

## Revised proposal read and final lock mode

On the populated 1,000 repeat, the original proposal hydration once touched 42,138 shared buffers in 23.442 ms. That query let PostgreSQL reorder joins around the selected endpoints. The final query materializes the left proposal positions and uses keyed lateral lookups of the two immutable findings, inputs and creation catalog rows. This preserves the bounded page and avoids relying on the planner to choose the endpoint-first shape.

A controlled comparison read first and deep pages for the same three published runs with the original and revised SQL. The serialized row digests agreed. On this later catalog state the original slow plan did not recur. For the deep page of the original 1,000 repeat, which previously used the adverse plan, the original query used 0.787 ms and 133 shared hits. The revised query used 0.319 ms and 103 hits. Across all six pages the revised query used 0.227–1.720 ms and 92–329 shared hits.

The final implementation was repeated on two new source pairs in the populated catalog. Finance dispositions exactly matched the earlier size-equivalent runs. Both measurements overlapped the full/bounded regression and volume test. The acquisition-to-return measurement starts after the source lock statement completes and includes the remaining purpose/run locks, database transaction and commit. It excludes any time spent acquiring the source locks.

| Workload | Whole active s | Apply s | Finalize s | Remaining target s | Apply page p50 / p95 / max ms | Source locks acquired to return p50 / p95 / max ms |
| -------- | -------------: | ------: | ---------: | -----------------: | ----------------------------: | -------------------------------------------------: |
| 1,000    |         10.181 |   3.816 |      0.985 |              1.819 |   116.386 / 185.215 / 216.272 |                         95.294 / 149.020 / 189.982 |
| 10,000   |        108.665 |  36.846 |      5.700 |            -47.665 |   112.684 / 153.861 / 471.962 |                         92.954 / 131.953 / 456.483 |

## Deliberate PostgreSQL contention

The lock drill used independent connections and observed the contender's wait on the source row before deliberately holding it for about 120 ms more. When Apply locked first, both source locks were held through commit for 663.237 ms from the lock statement result, including worker startup and the deliberate wait. The publisher committed its held publication 61.910 ms after Apply committed. The accepted match and active claims remained available as a current dispute. In the reverse direction, Apply waited for the publisher. It resolved the staged proposal as withheld 130.770 ms after publication committed and the fresh cutoff became available. A separate purpose-lock test exercised the 500 ms timeout. The timed-out call retained the prior cursor and a fresh call progressed after release.

These deliberately held transactions measure correctness under contention. They are separate from ordinary page quantiles and do not estimate normal lock-hold durations.

## 100,000 per source

The volume fixture prepared CSVs in 10,000-row shards and bulk-populated the synthetic canonical and origin facts under existing PostgreSQL constraints. Fixture setup took 199.538 s and is outside the engine timing. The normal application path processed all 100,000 input records per side and all 200,000 findings through Finalize. The run shared the development host, used the initial proposal query and purpose lock mode, and kept all financial constraints active. The revised query and final lock mode were measured on the 1,000 and 10,000 repeats above.

| Stage                     | Elapsed s | Calls |     Page p50 / p95 / max ms |
| ------------------------- | --------: | ----: | --------------------------: |
| Admission                 |     0.074 |     1 |                             |
| Input loading             |    74.615 | 1,576 |   45.159 / 60.855 / 319.095 |
| Start search              |     0.020 |     1 |    19.977 / 19.977 / 19.977 |
| Structural search         |   212.202 | 3,126 |   63.121 / 97.937 / 443.403 |
| Evaluate staged proposals |   134.234 | 3,126 |   39.481 / 65.171 / 389.784 |
| Enter Apply               |     0.033 |     1 |    32.681 / 32.681 / 32.681 |
| Apply pages               |   260.663 | 3,125 | 73.883 / 138.300 / 1195.910 |
| Enter reporting           |     0.016 |     1 |    15.544 / 15.544 / 15.544 |
| Report pages              |    37.536 | 3,126 |   11.275 / 16.844 / 171.077 |
| Total                     |   719.391 |       |                             |

Admission through evaluation took 421.143 s, already 60.143 s above the 361 s whole-engine target. Full Apply moved from revision zero through revision 85,168, produced 85,168 accepted matches, 170,336 open full claims and one acceptance audit per decision. The 95 withheld proposals consisted of 48 eligibility changes and 47 reference changes. The bilateral report sealed all admitted findings and one completion audit. Apply processed 326.7 matches and 653.5 claims per second. Its final report page took 18.569 ms. The full pipeline finished 358.391 s above the target. Capacity remains open.

| 100,000 Apply page operation               | SQL p95 ms |
| ------------------------------------------ | ---------: |
| Source locks                               |      2.820 |
| Rehydrated reciprocal proposals            |      6.630 |
| Current eligibility and required reference |      9.800 |
| Current active claim lookup                |      4.600 |
| Match insert                               |     16.490 |
| Full claim insert                          |     13.210 |
| Purpose revision mutation                  |      3.590 |
| Decision audit insert                      |      6.490 |
| Proposal disposition update                |      8.830 |
| Apply checkpoint                           |     10.190 |
| Last SQL event to return                   |     27.382 |

The volume historical-claim sample used the scoped history index, with 0.412 ms, 148 shared hits and six reads. The live-claim sample used the partial active index, with 0.267 ms, six hits and seven reads. The live evidence sample used scoped canonical, observation and trusted-key rejection indexes in 3.813 ms with 725 hits and 25 reads.

| Relation                            | Heap growth MiB | Index growth MiB |
| ----------------------------------- | --------------: | ---------------: |
| `reconciliation_matches`            |           17.98 |            21.61 |
| `reconciliation_match_participants` |           21.82 |            41.20 |
| `reconciliation_run_findings`       |           35.72 |             0.16 |
| `audit_events`                      |           44.30 |            12.88 |

Apply through publication produced 459.29 MiB in WAL for the dedicated instance. Allocated PHP heap high-water was 71.5 MiB and process peak RSS was 81.1 MiB. Source evidence, ingestion, initial staging and input loading are outside these relation-growth deltas.

A read-only check on the completed volume compared both proposal queries against the same captured rows. Both first and deep pages returned identical records. At the deep cursor the original query used 0.207 ms and 165 shared hits. The final query used 0.190 ms and 135 hits. A 64-canonical ledger sample found 32 claims at revision 32 and 64 current claims. The historical query used the scoped history and purpose revision keys at 0.268 ms and 198 shared hits. The active lookup used the partial active-claim index at 0.067 ms and nine hits.
