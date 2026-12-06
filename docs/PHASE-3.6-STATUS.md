# Phase 3.6 status

## Starting checkpoint

Approved and checked-out commit `01d5e7f40a8bfc704c2f9560f80216087cf1d576`. Inherited evidence records 356 PostgreSQL tests, 2,907 assertions, static and frontend checks, and manual acceptance. The three unrelated local edits in `AGENTS.md`, `app/Providers/HorizonServiceProvider.php` and `bootstrap/providers.php` have combined binary diff SHA-256 `bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646`.

Verified implementation checkpoint `032dc3fa97d224d8649859dea80044a290f090ec`. Its three commits separate page persistence, published input reads, and customer request and regression harness changes.

| Unit | Implementation | Verification |
| --- | --- | --- |
| Baseline and financial invariants | Reviewed money, exact lineage, query and worker boundaries and recorded the invariant matrix. | Starting commit and unrelated diff verified. PostgreSQL 18.7 fresh migrations and 192 focused tests with 1,486 assertions passed. |
| Normalization and PostgreSQL performance | Bounded page authority, source-prefix validation, scoped identity prefetch and bulk inserts. | Narrow 99,999 rows in 142.064 seconds active with 36 ms page-write p95. Full-size stable overlap matched its outcome and evidence oracle. Warm repeats, one cold database sample, rejection-heavy, wide CSV/XLSX, hot history, database plans and shared queue contention recorded. |
| Customer reads and polling | Request-local membership reuse and unchanged-status poll shortcut. | Actual Chrome measured 49 to 22 for catalog, 129 to 60 for Prepared detail, and 43 to 9 for active polling. New poll and authority tests passed. |
| Reprocessing, releases and recovery | Current lifecycle retained. Actual minute-scheduler, Horizon and Redis interruption drills. | Two no-progress recoveries took about 218 seconds to replacement claim and exceeded the 180-second target. Redis restart, old-worker rejection, capable retry and compatible build replay verified. Every recovered normalization had exact counts and one publication audit. |
| Phase 4 read boundary | Added `PublishedInputs`, its server-owned cutoffs and current hold check. | Separate PostgreSQL connections verified concurrent publication, fixed traversal, role scoping and independent hold reasons. |
| Migration rehearsal, regression and quality | Rehearsed both historical migrations with 38 publications and 110,899 rows. Added a bounded Pest runner. | Historical fingerprints matched. Validated FKs, measured WAL and lock behavior. Full and bounded PostgreSQL regressions each passed 360 tests and 2,960 assertions. Larastan, isolated Pint, Vue, Vite, Blade, parity and diff checks passed. |

Phase 3.6 ended with recovery timing open. Phase 3.6.1 verified the ten-second cadence and submitted a development closure recommendation for architectural approval. Larger hot-key histories, additional cold and maximum-size repetitions and the retained release gates remain open. The disposable services and temporary probes were removed. The development services and unrelated local edits were preserved. Phase 4 requires architectural review. [Phase 3.6.1 status](PHASE-3.6.1-STATUS.md)
