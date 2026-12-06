# Phase 3.6.1 status

Approved starting checkpoint `9e546e1a947ebeb12a860ef8cd6bf77f1a191997`. Phase 3.6 verified 360 PostgreSQL tests and 2,960 assertions, including the bounded 128 MiB run. The starting acceptance blocker was replacement claims exceeding 180 seconds in two real no-progress interruptions.

Implementation checkpoint `2696acbc92186a740a5f978b66497e0a2ca6e00e`.

| Unit | Implementation | Verification |
| --- | --- | --- |
| Recovery timing and scheduler design | Traced claim expiry, discovery, retry eligibility, redispatch and claim acquisition. A 15-second sweep leaves no nominal headroom for the second 30-second backoff. | Starting checkpoint and unrelated diff confirmed. Read the actual Laravel repeat loop and PostgreSQL lifecycle. |
| Bounded dispatcher scheduling | Native 10-second background normalization sweep and existing PostgreSQL lock/statement deadlines on the initial due scan. | 16 focused tests and 196 assertions passed, including a blocked scan, next-sweep recovery and concurrent reservation. |
| Live interruption and retry evidence | Isolated PostgreSQL, Redis and Horizon with native 10- and 15-second scheduling and temporary timestamp probes. | The awake ten-second run recovered within 170.127 s, including the second backoff and immediately-after-tick alignments. A 15-second second retry took 180.068 s. An initial run with a host-suspend scheduler gap reached 198.880 s on the ten-second cadence. Captured each separately. Independent reads verified ordering, outcome and audit counts, visibility and retry exhaustion. |
| Workload and dispatcher bounds | Two narrow 10,000-row runs, a two-worker shared queue, due-scan plans and a 105-head capacity fixture. | The standalone 10,000-row run took 13.663 s active with 36 ms page p95. The shared queue drained in 7.623 s. Scheduled sweeps reserved 100 and then five heads, with the same-source follower blocked. |
| Regression and quality | Ran the existing full and low-memory regressions plus all requested quality checks. | Both PostgreSQL regressions passed 362 tests and 2,973 assertions. Focused tests, Larastan, isolated-candidate Pint, frontend and translation checks, and whitespace checks passed. |
| Preservation | Removed the disposable services, synthetic storage and temporary probes. | Development services remained running and the combined unrelated Git diff retained its original SHA-256. |
| Closure review | Consolidated findings and operating instructions. | The development target was met in the continuously running ten-second trials. Recommend Phase 3 closure for development. Architectural approval remains pending. |

Implementation files were `routes/console.php`, `app/Modules/Transactions/Console/DispatchPendingNormalizations.php` and `tests/Feature/Transactions/NormalizationConcurrencyTest.php`. The [recovery report](PHASE-3.6.1-RECOVERY.md) records the measurements and release gates. The earlier review, benchmarks and invariant matrix carry the follow-up disposition. The operations guidance is in the recovery report, README, Ingestion and Transactions, and the rationale is recorded as D036.
