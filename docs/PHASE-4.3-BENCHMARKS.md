# Phase 4.3 benchmarks

## Workload and method

Local PostgreSQL 18.7 in Docker on macOS arm64, PHP 8.5.12 with a 128 MiB memory limit. Each run used a disposable PostgreSQL database and isolated evidence storage. Timings exclude fixture preparation, explicit ANALYZE and EXPLAIN. The published fixtures use independent USD sources across four civil dates. They exercise the production admission, load, search, exact evaluation and finding writes. The ordinary 10,000 case has approximately 10% unmatched records and discrepancies at roughly one in 19 reference matches. The 1,000 hot-reference run adds 150 records per side arranged in four repeated-reference groups and 12 accepted observations of one canonical. The 1,000 row-fallback run uses a solely row-identified right source. Purpose revision is zero for these timings.

The first pass tested the projection correction and an earlier candidate-query shape on a quiet host. The second pass used the final candidate query and ran alongside regression suites and volume fixture preparation. Compare these as separate conditions. SQL counts are application events per call and exclude PostgreSQL trigger statements. p95 uses the nearest rank, so p95 and max coincide when there are 16 pages. Allocator peak uses allocated PHP heap and RSS is the process high-water including fixture preparation.

## Controlled historical input projection comparison

Run the original `8159bbc` and revised `PublishedInputs::page` implementations against the same source cutoff, filters and cursor. Compare serialized result digests for every call. All checked digests agreed. Sample both sources on warm first and 80th-percentile cursor pages, three calls of each edition per page. Output includes exact unit, instant, reference ambiguity, winners and provenance and exclusion flags. PostgreSQL measurements below use `EXPLAIN (ANALYZE, BUFFERS)` after the repeated reads. The application measures the full authorized call separately.

| Catalog and page, 128 rows                          | Original server ms and shared hits | Revised server ms and shared hits | Application median ms, original → revised |
| --------------------------------------------------- | ---------------------------------: | --------------------------------: | ----------------------------------------: |
| 10,000 stable left, first                           |                      4.508 / 1,614 |                     3.420 / 1,433 |                           17.778 → 15.333 |
| 10,000 stable left, deep                            |                      5.563 / 2,114 |                     3.822 / 2,186 |                           14.019 → 15.845 |
| 10,000 stable right, first                          |                      6.538 / 1,775 |                     3.459 / 1,436 |                           14.210 → 21.685 |
| 10,000 stable right, deep                           |                      5.163 / 2,124 |                     5.473 / 2,187 |                           24.827 → 23.571 |
| Populated catalog, hot 1,000 left, first            |                      9.036 / 5,894 |                     3.015 / 2,455 |                           33.941 → 22.183 |
| Populated catalog, hot 1,000 left, deep             |                     13.456 / 8,916 |                     3.040 / 2,724 |                           24.970 → 23.306 |
| Populated catalog, selective hot 1,000 right, first |              1,367.920 / 2,630,686 |                     3.534 / 1,438 |                        1,192.791 → 24.403 |
| Populated catalog, selective hot 1,000 right, deep  |              1,341.435 / 2,631,436 |                     3.704 / 2,200 |                        1,169.229 → 26.318 |
| Populated catalog, row fallback right, first        |                      5.358 / 1,433 |                     3.110 / 1,433 |                           15.196 → 16.857 |
| Populated catalog, row fallback right, deep         |                      3.996 / 1,931 |                     3.002 / 1,931 |                           17.681 → 14.851 |

The slow original plan used `import_rows_validation_revision` through the reference and instant projections before probing observations. It visited about 2,012 import rows on each of 128 loops in each projection. The revised plan first takes the keyed canonical `LIMIT`, then traverses through the accepted observation predicates and joins exact import-row identity for provenance. On the slow right-hand shape, the reference path reached one import row per loop and the instant path reached none for this fixture. Deep canonical selection used `transaction_tenant_date` and first-page selection used `transaction_source_date`. The new projection uses the same snapshot and evidence predicates in one statement. Planner settings and integrity constraints stayed active. Phase 4.2 had previously measured 1,272.294 ms and 1,824,085 hits in the same adverse join order.

Timings in a favorable original plan remain in the same range, including small regressions on some single samples. The confirmed availability improvement is removal of this observed import-row-first plan shape. The two measured 1,000-record load calls below meet the unchanged 3-second development expectation. This does not establish a production latency guarantee.

## Stage timing on final candidate query

Elapsed values are seconds. Rows labeled proposals and discrepancies count endpoints. The signed delta lives on one side of each discrepancy.

| Workload per source             | Admit |  Load | Begin search | Structural search | Evaluate and seal |  Total | Future whole-engine target | Remaining budget |
| ------------------------------- | ----: | ----: | -----------: | ----------------: | ----------------: | -----: | -------------------------: | ---------------: |
| 1,000 hot, shared host          | 0.096 | 0.978 |        0.025 |             2.303 |             3.407 |  6.809 |                         12 |            5.191 |
| 1,000 row fallback, shared host | 0.049 | 0.869 |        0.014 |             2.546 |             3.636 |  7.114 |                         12 |            4.886 |
| 10,000 stable, shared host      | 0.055 | 9.378 |        0.018 |            27.633 |            11.880 | 48.964 |                         61 |           12.036 |

The 10,000 case yielded 17,052 proposal, 948 discrepancy and 2,000 unmatched endpoints. The hot run yielded 1,450 proposal, 80 discrepancy, 300 incomplete and 170 unmatched endpoints. The row-fallback run yielded 1,000 ineligible, 900 ambiguous and 100 unmatched endpoints. None of these workloads reached Apply or Finalize.

| Workload           |    Load p50 / p95 / max ms |  Search p50 / p95 / max ms | Evaluation p50 / p95 / max ms |
| ------------------ | -------------------------: | -------------------------: | ----------------------------: |
| 1,000 hot          | 55.279 / 104.475 / 104.475 |  69.820 / 97.813 / 102.540 |    86.537 / 140.521 / 619.162 |
| 1,000 row fallback |   52.276 / 73.590 / 73.590 | 72.968 / 128.057 / 180.349 |   110.354 / 223.285 / 240.711 |
| 10,000 stable      |  53.170 / 96.064 / 267.884 | 75.445 / 155.347 / 640.113 |     35.136 / 55.944 / 102.292 |

| Operation                                |          Statements | 1,000 hot p95 ms | 1,000 row fallback p95 ms | 10,000 stable p95 ms |
| ---------------------------------------- | ------------------: | ---------------: | ------------------------: | -------------------: |
| Admission                                |                  22 |   95.562 elapsed |            49.114 elapsed |       54.744 elapsed |
| Load page                                |                  11 |  104.475 elapsed |            73.590 elapsed |       96.064 elapsed |
| Start search                             |                   8 |   25.380 elapsed |            13.723 elapsed |       18.304 elapsed |
| Search page                              |               14–15 |   97.813 elapsed |           128.057 elapsed |      155.347 elapsed |
| Historical competition SQL               |    1 per keyed page |           13.240 |                     7.030 |                9.400 |
| Finding insert SQL                       | 1 per nonempty page |           52.580 |                    57.120 |               73.930 |
| Search checkpoint and transition SQL     |          1 per page |            4.650 |                     5.610 |               11.850 |
| Evaluation page                          |  11 in the fixtures |  140.521 elapsed |           223.285 elapsed |       55.944 elapsed |
| Finding update SQL                       | 1 per nonempty page |           15.390 |                    18.360 |               21.360 |
| Evaluation checkpoint and transition SQL |          1 per page |            8.370 |                    10.860 |                4.380 |

Search-to-evaluation and evaluated transitions commit with the last page. Page quantiles include those calls. Probe and write timings are SQL event durations within the elapsed page, so their quantiles cannot be added.

The ordinary search sample used the `observation_accepted_reference_probe` index-only scan and keyed canonical lookups. A 16-anchor page took 0.463 ms and 161 shared hits. The captured hot 64-anchor page used the same reference index, with 11.69 relevant observations per anchor on average, and ran in 9.735 ms with 4,812 shared hits. The early query could scan 250 canonical rows per anchor on the 1,000-record date band. The final lateral canonical lookup constrains the observation to its exact scoped canonical before the direction and date tests. The evidence and distinct-canonical sentinels bound the proof returned. The index can still examine entries rejected by date, unit, direction or cutoff. The existing statement timeout then rolls the page back, preserving the prior checkpoint.

The shared-host process reported 64.5 MiB allocated PHP heap peak and 77.7 MiB RSS peak. The 10,000-per-source run grew the findings heap by 5,873,664 bytes and indexes by 3,391,488 bytes. The hot run added 581,632 heap and 327,680 index bytes. In the row-fallback run, PostgreSQL reused heap pages and allocated 344,064 index bytes. Index creation and source data growth happen before matching and are excluded from these deltas.

The quieter exploratory pass recorded 0.561 s and 0.591 s input loading at 1,000 per source and 6.299 s at 10,000 per source on the same final projection. Search and evaluation in that pass totaled 3.728 s (hot 1,000), 2.856 s (ordinary 1,000), and 30.163 s (ordinary 10,000). Those exploratory engine values predate the final candidate access path and should be read as iteration measurements.

## Boundary competition, holds and repeated comparison

An independent workload used 1,000 published records per source, 80% with an opposite-side reference absent, 30 right-side published conflicts, and 50 structurally relevant right-side records dated one day beyond the right report cutoff. The admitted run had 1,000 left and 950 right inputs. Both iterations returned the same 1,650 unmatched, 30 ineligible, 30 ambiguous, 226 proposal and 14 discrepancy endpoints. All 50 out-of-scope competitors were represented by boundary flags on the left findings and stayed outside the 1,950 admitted outcomes.

| Equivalent run            | Admit / load / begin / search / evaluate s | Total s | Remaining from 12 s | Probe SQL p95 ms | Slow sample EXPLAIN ms / shared hits |
| ------------------------- | -----------------------------------------: | ------: | ------------------: | ---------------: | -----------------------------------: |
| First, shared host        |      0.047 / 1.047 / 0.016 / 1.614 / 1.676 |   4.400 |               7.600 |            6.630 |                          1.018 / 271 |
| Repeat, populated catalog |      0.044 / 0.754 / 0.011 / 1.139 / 1.377 |   3.325 |               8.675 |            3.960 |                          0.934 / 258 |

The repeat also reproduced the original slow projection against both source sides. The old deep right page used 2,238.955 ms and 3,693,333 shared hits. The revised deep page used 2.738 ms and 1,301 hits with the same digest. The first fixture and the repeated populated fixture use equivalent inputs and different source identities.

A further A/B comparison ran the complete input loader with either edition in a separate PHP process against the same source IDs and pinned filter dates. By this point PostgreSQL statistics and caches had warmed and the original projection selected favorable plans. The complete input record digests, excluding only the new run ID, agreed for both workloads.

| Pinned scope replay                         | Original total ms | Revised total ms | Original → revised p95 page ms | SQL per page in both |
| ------------------------------------------- | ----------------: | ---------------: | -----------------------------: | -------------------: |
| Boundary workload, 1,000 left and 950 right |           717.637 |          756.253 |                65.832 → 85.487 |                   11 |
| Stable workload, 10,000 per source          |         7,630.445 |        7,432.997 |                68.962 → 56.298 |                   11 |

## Deliberate lock contention

A separate independent process attempted to advance the same run held under a `FOR NO KEY UPDATE` lock. In the first iteration the controller held the lock for 455.842 ms including child startup and 120 ms after observing the database wait. The child finished in 520.336 ms and the checkpoint reached 64. In the second the controller held for 937.076 ms including startup and 600 ms after observing the wait. The child reached PostgreSQL's 500 ms lock timeout and the checkpoint stayed at 64. A fresh call after release took 50.913 ms and advanced to 128. These deliberately held transactions are separate from regular page timings. The product normally releases the run lock when each page transaction commits.

## 100,000 records per source

Both sides reached the actual 100,000-record run limit and the run sealed 200,000 findings through the normal application actions. Fixture preparation took 188.011 s. For this volume only, the fixture prepared CSVs in 10,000-row shards, then bulk-populated the synthetic canonical and origin observations and published their executions using existing PostgreSQL constraints. Input loading, search, reciprocal evaluation and findings used the same production paths as the smaller fixtures. The timing overlapped other local test and benchmark work. It measures the stable broad workload once.

| Stage                      | Elapsed s | Calls | Statements per call |   Page p50 / p95 / max ms |
| -------------------------- | --------: | ----: | ------------------: | ------------------------: |
| Admission                  |     0.048 |     1 |                  22 |  48.318 / 48.318 / 48.318 |
| Input loading              |    86.583 | 1,576 |                  11 | 51.438 / 79.114 / 373.028 |
| Begin search               |     0.011 |     1 |                   8 |  11.450 / 11.450 / 11.450 |
| Structural search and seal |   183.617 | 3,126 |               14–15 | 54.832 / 84.550 / 374.012 |
| Evaluation and seal        |    80.929 | 3,126 |                  11 | 25.061 / 32.303 / 307.334 |
| Total                      |   351.189 |       |                     |                           |

The 361 s whole-engine target leaves 9.811 s after the measured stages. Apply and Finalize still need a capacity budget. Search spent 6.100 ms p95 on the probe SQL, 45.540 ms on the finding insert and 6.930 ms on the checkpoint. Evaluation spent 9.790 ms p95 on the finding update and 2.100 ms on the checkpoint. The sampled 32-anchor probe used the accepted-reference index and touched 285 shared hits and four reads in 0.846 ms. Revised first/deep 128-row projections took 2.217–2.914 ms and 1,744–2,445 hits, with no disk reads in those samples. All projection digests agreed with the original edition.

Final counts were 170,526 proposal, 9,474 discrepancy and 20,000 unmatched endpoints. Findings grew the heap by 44,220,416 bytes and indexes by 33,251,328 bytes. The accepted reference index occupied 27,508,736 bytes after setup. PHP allocated-heap high-water was 64.5 MiB and RSS high-water was 93.2 MiB. The observed volume is verified for staged matching. Production index deployment, colder and more contended access paths, longer accepted histories at full volume, and whole-engine capacity remain open.

## Long accepted history and bounded seal verification

A same-canonical synthetic history with 1,025 accepted observations exercised the evidence sentinel separately from distinct-canonical overflow. The bounded competition query used 1.606 ms and 1,296 shared hits in EXPLAIN. The corresponding historical input projection used 5.399 ms and 4,167 hits. The querying side retained one sample and recorded `evidence_limited` with unknown degree. Its otherwise sole counterpart recorded reciprocal incompleteness. Both abstained.

The initial runs above used a full-run bilateral check on the final evaluation checkpoint. A repeat on the populated 10,000-per-source catalog hit the 3 s statement timeout on that check. The transaction rolled back the last page. The final implementation verifies bilateral outcomes by keyed lookup on each right-side evaluation page, after the left side has evaluated. The seal relies on the durable page proofs. The original bulk scan could change plans as the findings table grew. There is no full-run scan at the new seal.

Retrying the exact rolled-back page with the bounded check sealed the 10,000-per-source run in 49.888 ms. The two evaluation reads used the scoped position and identity indexes, at 0.136 and 0.112 ms and 100 and 101 shared hits. The finding update took 7.480 ms and the run checkpoint update took 2.310 ms. The 1,000 boundary run with the initial check recorded 22.814 ms to begin search, 48.260 ms for the final search page, and 68.657 ms for the evaluation seal, including a 48.240 ms checkpoint update. These are control-flow measurements with one sample per transition.

## Final 100,000-per-source repeat

A fresh admission replayed the same source cutoffs and filters after installing the bounded seal. The catalog retained the earlier run and its findings. This repeat shared the host with the final regression suites and measured the same application paths through the revised seal. Comparing the complete persisted records by canonical identity yielded 200,000 paired findings and zero differences across positions, degrees, samples, blockers, outcomes and discrepancies.

| Stage                      | Elapsed s | Calls | Statements per call |    Page p50 / p95 / max ms |
| -------------------------- | --------: | ----: | ------------------: | -------------------------: |
| Admission                  |     0.061 |     1 |                  22 |   61.297 / 61.297 / 61.297 |
| Input loading              |    79.719 | 1,576 |                  11 |  47.586 / 70.500 / 244.978 |
| Begin search               |     0.012 |     1 |                   8 |   11.755 / 11.755 / 11.755 |
| Structural search and seal |   224.761 | 3,126 |               14–15 | 66.962 / 105.677 / 406.235 |
| Evaluation and seal        |    97.140 | 3,126 |                  11 |  28.870 / 45.728 / 303.368 |
| Total                      |   401.693 |       |                     |                            |

Search probe, finding insert and checkpoint p95 were 7.880, 55.540 and 4.300 ms. The sampled 32-anchor probe ran in 1.591 ms and touched 282 shared hits and seven shared reads. The final search page took 43.438 ms, including a 1.820 ms checkpoint update. Evaluation finding update and checkpoint p95 were 15.680 and 3.120 ms. The final evaluation page took 17.630 ms, including a 1.160 ms checkpoint update. Under the larger populated findings catalog the full run spent most of its added time in search and ordinary evaluation pages.

The repeat used 52.5 MiB allocated PHP heap and 80.1 MiB peak RSS. The findings heap grew by 32,112,640 bytes and its indexes by 33,480,704 bytes. This repeat exhausted the 361 s whole-engine target and ran 40.693 s over before Apply or Finalize. The first run left 9.811 s under different host and catalog conditions. Capacity for the full financial engine and for stressed Phase 4.3 workloads remains open.
