# Phase 4.5 background execution benchmarks

## Workload and method

A shared Apple Silicon development host ran PHP 8.5.12 with a 128 MiB worker cap, PostgreSQL 18 and Redis 8 in disposable containers, and Horizon with the existing three-worker production supervisor profile. The scheduler used its ordinary cadence. Two independent organizations used 1,000 and 10,000 published records per source. Both fixtures used immutable references and normalized USD evidence, with roughly 10% unmatched by reference and about 5% amount differences. Final counts were 853 and 8,526 matches, respectively. All inputs were reported. The measurement did not reuse the development database, queue or private evidence storage.

The first run started the scheduler after both fixtures had been admitted, so admission totals include about 28 s spent before services started. Redis Horizon job timestamps separate push and queue wait. Worker job events measure active processing, including claim setup, page selection, lease release and logging. PostgreSQL page timing starts at `SET TRANSACTION` and ends at successful commit. Per-stage page timing uses application monotonic elapsed milliseconds. SQL counts include client-visible page setup and page queries. PostgreSQL-internal deferred trigger queries do not appear in client statement counts. PHP heap is allocated process peak and RSS is the OS process high-water mark. Page percentiles use median and nearest-rank p95.

## First shared-queue run

| Metric                                                   |              1,000 per source |             10,000 per source |
| -------------------------------------------------------- | ----------------------------: | ----------------------------: |
| Admission to first claim                                 |                      53.279 s |                      55.331 s |
| Service startup to first claim                           |                      25.582 s |                      27.663 s |
| First Redis push to dequeue                              |                       0.667 s |                       2.647 s |
| Worker active across deliveries                          |                      12.731 s |                      81.899 s |
| Time inside committed page transactions                  |                      12.115 s |                      76.219 s |
| Remaining worker time outside measured page transactions |                       0.616 s |                       5.679 s |
| First claim to report commit                             |                      12.678 s |                      81.792 s |
| Total admission to report commit                         |                      65.957 s |                     137.122 s |
| Deliveries / successful claims                           |                         1 / 1 |                         5 / 5 |
| Redis queue time for continuations                       |                             — |                   7.7–20.1 ms |
| Acknowledgement to next worker start                     |                             — |                        4–7 ms |
| Committed pages                                          |                           147 |                         1,416 |
| Page transaction p50 / p95 / max                         | 57.857 / 230.380 / 445.320 ms | 47.777 / 101.473 / 673.622 ms |
| Client SQL in measured pages                             |                         2,794 |                        27,030 |
| Client SQL per page p50 / p95 / max                      |                  16 / 32 / 32 |                  16 / 32 / 32 |
| Peak allocated PHP heap / process RSS                    |               54.5 / 83.8 MiB |               52.5 / 72.6 MiB |

| Stage             | 1,000 pages / active seconds | 1,000 p50 / p95 / max ms | 10,000 pages / active seconds | 10,000 p50 / p95 / max ms |
| ----------------- | ---------------------------: | -----------------------: | ----------------------------: | ------------------------: |
| Load              |                   16 / 0.844 |           49.5 / 93 / 93 |                   158 / 8.802 |            48 / 108 / 210 |
| Structural search |                   33 / 2.024 |           59 / 103 / 106 |                  315 / 22.250 |             68 / 94 / 412 |
| Evaluate          |                   32 / 2.013 |            60 / 97 / 103 |                  314 / 10.639 |             33 / 40 / 260 |
| Apply             |                   33 / 6.549 |          173 / 440 / 447 |                  314 / 31.182 |            87 / 158 / 682 |
| Report            |                   33 / 0.851 |             27 / 48 / 50 |                   315 / 5.028 |              15 / 25 / 44 |

In this sample the first two reservation writes preceded actual Redis push by 12.9 ms and 3.9 ms. Across nine scheduler launches there were 10–11 s between launches, with an observed background process launch median of 6.36 ms and maximum of 18.90 ms. These launch timings exclude sweep execution and worker processing. A 600-row normalization job ran on the same queue and finished in 0.973 s before the reconciliation workers started. An ingestion parse overlapped both active runs and finished in 0.173 s. A controlled PostgreSQL competition case independently reached the 500 ms purpose lock timeout, kept the prior checkpoint and let a separate purpose using the same two sources complete while the lock was held. Existing independent publication and Apply tests observed both sides of the source lock, including the fresh publication cutoff after waiting.

## Repeat with active ingestion and normalization

The repeat used the same two independent source pairs and evidence under a separate purpose, so it committed the same 853 and 8,526 matches with fresh purpose revisions. While both runs were active, a third organization requested normalization of 3,000 rows and an ingestion parse. The normalization job ran for 8.496 s and overlapped both runs. The ingestion parser took 0.116 s on a worker and overlapped the larger run. The parser request reached its next minute-based recovery scan before processing. The two reconciliation runs made progress while the other jobs ran. The initial reconciliation wait includes starting `schedule:work` before the next minute boundary. Thereafter the eleven reconciliation sweeps were ten seconds apart.

| Metric                                     |              1,000 per source |             10,000 per source |
| ------------------------------------------ | ----------------------------: | ----------------------------: |
| Admission to first claim / total wall time |             48.506 / 62.368 s |            48.406 / 147.624 s |
| Worker active / inside page transactions   |             13.948 / 13.060 s |             99.271 / 92.232 s |
| Page transaction p50 / p95 / max           | 94.234 / 165.614 / 195.028 ms | 70.020 / 120.882 / 241.597 ms |
| Source-lock statement p50 / p95 / max      |      1.620 / 5.200 / 5.520 ms |      1.085 / 2.590 / 9.670 ms |
| Purpose-lock statement p50 / p95 / max     |      1.430 / 3.390 / 4.110 ms |      1.050 / 2.510 / 4.270 ms |
| PostgreSQL reservation to Redis push       |                       13.3 ms |                    2.9–6.2 ms |
| Redis queue time for continuations         |                             — |                   6.4–15.8 ms |
| Peak allocated PHP heap / process RSS      |               52.5 / 72.8 MiB |               52.5 / 72.6 MiB |

Lock timings are client statement duration including query, round trip and potential wait. The two runs kept the same page counts, SQL counts and deliveries as the first benchmark. With independent organizations there were no lock timeouts in the repeat. Purpose and source competition used the separate controlled PostgreSQL cases above.

## Dispatcher backlog

In a separate disposable PostgreSQL and Redis run, 105 admissions were interleaved evenly across three organizations. The first due sweep reserved and pushed the oldest 100 in 849.572 ms, covering 34, 33 and 33 runs per organization. The second sweep pushed the remaining five in 65.380 ms and reached 35 for every organization. A third sweep took 4.129 ms and pushed zero. Redis held exactly 105 distinct reservations. These service timings include indexed discovery, all reservation commits and Redis enqueue. They exclude command startup and financial processing.

## Capacity and queue assessment

The active targets stay at 12, 61 and 361 seconds for 1,000, 10,000 and 100,000 inputs per source. Phase 4.4 established 10.181, 108.665 and 719.391 seconds on its final comparable development runs. The first Horizon sample exceeded both measured active targets. Its 10,000-per-side queue wait between slices stayed under 21 ms and its largest combined stage costs were Apply and structural search. Active worker overhead also includes permission checks and persistence surrounding page transactions. The observed page cost is the larger capacity concern than continuation queue waits.

The existing `default` queue is sufficient for continued development at the measured workload. The record includes a separate simultaneous-worker-loss test that exceeded the conditional replacement-claim target by as much as 3.942 s. Keep queue separation a capacity decision for Phase 4.7 after testing sustained backlog, noisy concurrent organizations, lock waits, customer-like data and operator recovery. A 100,000-per-source Horizon run and its memory, throughput, contention and queue-fairness envelope remain open. The inherited commercial gates remain open. [Inherited Phase 4.4 capacity evidence](PHASE-4.4-BENCHMARKS.md) · [Worker recovery evidence](PHASE-4.5-RECOVERY.md)
