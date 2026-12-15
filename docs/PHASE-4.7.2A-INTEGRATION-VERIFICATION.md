# Phase 4.7.2A integration verification

Approved baseline `fe975b961f2a4a33c3732a75ecd170d27a69dadf`. This evidence covers installation of the approved guard in the Laravel migration path. [Integration checkpoint](PHASE-4.7.2A-STATUS.md#approved-finding-guard-integration)

## Migration and worker compatibility

The migration embeds the two reviewed statements. Both directions use `CREATE OR REPLACE FUNCTION`, letting PostgreSQL preserve the function identity and its trigger attachment in the Laravel migration transaction. The new branch covers zero- and one-sample INSERTs under the same run lock. Any miss takes the original enforcement path. [Migration](../database/migrations/2026_12_15_001800_optimize_reconciliation_finding_guard.php) · [Review SQL](reviews/phase-4.7.2A/proposed-finding-guard.up.sql) · [Rollback SQL](reviews/phase-4.7.2A/proposed-finding-guard.down.sql)

The populated rehearsal used the completed mixed-workload clone. The installed forward definition matched the measured prototype byte for byte, and rollback restored the byte-identical original. Sorted full-row digests matched across all 29 application tables before migration, after migration and after rollback. The function OID, trigger identity and definition, and relation OIDs and physical file identifiers all matched. The comparison excluded the migration bookkeeping table.

A prestarted worker paused after each of its first two 64-row Search INSERTs with its page transaction still holding the run lock. A separate connection with a 1.5-second lock timeout ran Laravel forward and rollback during those pauses. The same worker and database session observed the original guard on page one, the optimized guard on page two and the restored original on the remaining four pages. One execution claim sealed 258 findings, 129 matches and 258 participant claims.

## Horizon and controlled INSERT methods

Both Horizon pairs clone identical admitted templates on PostgreSQL 18.7 and use Redis 8.12.0, the existing scheduler, Horizon configuration and 128 MiB PHP cap. Arm A uses the historical migration chain. Arm B applies the new Laravel migration. The reference workload has 1,000 records per source. The mixed workload exercises hot references, evolved evidence, ambiguity, holds, missing counterparts, date scope and a discrepancy. The independent oracle checks exact findings, matches, claims, revisions, report cursors and audit. Full-row digests compare 14 durable relations, excluding the existing timing and delivery fields declared by the benchmark script. File size and SHA-256 checks cover each archived source original. [Method](PHASE-4.7.2A-BENCHMARKS.md) · [Digest script](../tests/Profiling/Reconciliation/durable-digests.py)

All four Horizon runs sealed in one delivery apiece. Both pairs passed the oracle and all 14 relation digests, with two source originals verified in the reference pair and 12 in the mixed pair. Each run peaked at 52.5 MiB allocated PHP. Timings below are original → migrated.

| Workload and order  | Client finding INSERT (ms) | Server finding INSERT (ms) |    Search (s) |      Active (s) | Matches / claims |
| ------------------- | -------------------------: | -------------------------: | ------------: | --------------: | ---------------: |
| Reference, A then B |            547.14 → 321.12 |            481.44 → 253.26 | 1.488 → 1.310 | 11.273 → 10.595 |      853 / 1,706 |
| Mixed, B then A     |            638.57 → 319.68 |            564.26 → 252.81 | 1.710 → 1.290 | 12.575 → 11.833 |      983 / 1,966 |

The first controlled replay captured the production INSERT and checkpoint statements from a 193-pair fixture in a cloned reference catalog with a pending run. It warmed both arms twice and took 12 pairs at each position, alternating arm order. Arm B invoked the migration's `up()` inside each rollback-only measurement transaction. Median server INSERT time rose from 11.085 to 12.579 ms early, 11.964 to 12.308 ms deep, and 1.294 to 1.397 ms for the final single row. The open Horizon worker sessions reuse the installed function across pages, so the first-invocation replay represents a different workload. Both measurement methods run the production checkpoint update and force the deferred constraints before rolling back.

The steady-state replay prepared the same 193-pair fixture in the sealed mixed catalog, analyzed it, and cloned the searching fixture. Each arm used its own persistent connection and installed definition. The replay used identical INSERTs and checkpoints, discarded four warm-up pairs per position, and alternated arm order across 12 measured pairs. The immediate guard ran once per inserted row. Timings are original → migrated. The 12-sample p95 is the largest observation.

| Page           |       Server median / p95 (ms) | Immediate guard median / p95 (ms) | Server median reduction |
| -------------- | -----------------------------: | --------------------------------: | ----------------------: |
| Early, 64 rows |  9.370 / 9.873 → 6.353 / 7.978 |     7.076 / 7.475 → 4.083 / 5.213 |                   32.2% |
| Deep, 64 rows  | 8.534 / 12.195 → 6.694 / 7.490 |     6.048 / 8.386 → 4.162 / 4.865 |                   21.6% |
| Final, 1 row   |  0.394 / 0.507 → 0.356 / 0.443 |     0.190 / 0.262 → 0.147 / 0.209 |                0.038 ms |

The two full pages show a steady-state INSERT benefit. PostgreSQL time for the single-row page changed by tens of microseconds at the median. The cold and steady-state experiments used different catalogs and connection conditions. The source of the first-invocation regression remains unresolved.

## Financial regression and quality checks

The 16 archived direct-write cases produced the same SQLSTATEs and row digests under the original and migrated definitions. Production tests now assert rejected malformed, out-of-scope, stale and conflict-suppressed writes, exact prefix checks, successful statements across tenant and run boundaries, and rollback and replacement of a late Search lease. The preexisting independent run and purpose races, Apply fencing and exact customer golden fixtures remain part of the full suites.

The first ungrouped attempt inherited the host’s 128 MiB PHP limit and exhausted it in an ingestion test. A subsequent run reached Composer’s 300-second timeout, and the next retry on that disposable server encountered concurrent migration errors. The final runs use direct runners, separate fresh PostgreSQL instances and storage paths, and distinct 512 MiB and 128 MiB PHP limits. The Search lease regression also verifies recovery backoff before making the replacement delivery due.

The final full Pest suite and six-group 128 MiB suite each passed 487 tests and 4,497 assertions. Both runs used the same migration and test tree, verified by matching fingerprints before and after the runs. The disposable containers and their volumes were removed after capturing the evidence. The existing PostgreSQL, Redis and Mailpit development services remained healthy.

Pint, Larastan, tracked-file Prettier, Vue typecheck, isolated Vite build, Composer manifest and platform checks, and translation parity passed. The translation check compared 599 paired PHP keys with placeholders and found 120 Arabic JSON entries.

## Maximum-volume evidence and retained gates

The previous maximum remained applicable as measured prototype evidence. The reference harness, worker code, configuration and workload generator are the same. The installed forward function body matched the archived prototype digest `541bd0202cacd2a8d86a98389d89e021`, and rollback restored the archived original `74ca493f008216e997a0b11f4e792874`. The historical paired result had exact per-row digests across 14 relations and 20 file originals. Client finding INSERT fell 65.8%, PostgreSQL INSERT execution fell 71.5%, and active time fell from 670.228 to 642.666 seconds. There were 85,263 matches and 170,526 claims. The maximum qualification is deferred to Phase 4.7.3, where the 361-second target and 300 MiB exact-100,000-pair storage gate remain open alongside the 61-second 10,000-input target and shared-queue contention, overlapping workload and worker recovery requirements. Phase 4.7.4 still owns deployment, lock capacity, rollout, and rollback or repair rehearsal. [Maximum results](PHASE-4.7.2A-BENCHMARKS.md#interpretation) · [Qualification gates](PHASE-4.7-ROADMAP.md) · [Commercial gates](PHASE-4-ROADMAP.md#retained-commercial-gates)
