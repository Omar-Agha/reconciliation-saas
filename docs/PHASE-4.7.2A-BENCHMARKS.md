# Phase 4.7.2A benchmark method and results

Arm A is the production REC-01 candidate at `137a7c2085096743175c2e62d1f22dc2d9fe3b15`. Arm B loads the same PHP application and PostgreSQL relations with the isolated finding-guard prototype. The approved Phase 4.7.1 audit run remains a separate comparison. [Historical baseline](PHASE-4.7.1-PERFORMANCE-BASELINE.md) · [Prototype analysis](PHASE-4.7.2A-FINDING-WRITE-OPTIMIZATION.md)

## Environment and isolation

The audit uses PHP 8.5.12 with a 128 MiB Horizon worker cap and Xdebug disabled, Laravel 13.45.0, Horizon 5.52.0, PostgreSQL 18.7 and Redis 8.12.0. The shared Apple Silicon host runs Docker Desktop with three virtual CPUs, 3,052,343,296 bytes of VM memory and overlay2. PostgreSQL has 128 MiB shared buffers and 100 max connections, with fsync, synchronous commit and full-page writes enabled. The isolated cluster uses `pg_stat_statements.track=all` and the same settings in each arm. No planner setting or durability switch differs across arms.

New containers carry the labels `reconciliation.audit=471` and `reconciliation.checkpoint=472a` and bind to loopback PostgreSQL 54711 and Redis 54712. The production test database name `reconciliation_test` exists independently on that server. Separate physical database clones, Redis namespaces, private evidence roots, temporary uploads, independent Horizon processes and isolated schedulers are verified before each benchmark. The audit runtime has no development environment file. The first dispatch uses the regular due-sweep command after starting Horizon and the scheduler, eliminating minute-boundary startup as a systematic difference between the two arms. The controller starts the existing three-worker production supervisor profile. Active time sums Horizon job wall times. Service-start-to-terminal wall time is comparable across clones. The older admitted timestamp stays pinned and includes preparation-to-measurement delay.

## Fixtures and reproducibility

1. Initialize the disposable PostgreSQL and Redis services described in the [prior baseline reproduction](PHASE-4.7.1-PERFORMANCE-BASELINE.md#reproduce) and add `--label reconciliation.checkpoint=472a` to each container. Use the same PHP environment and database/Redis guards. Install `pg_stat_statements` on each disposable seed database before migration.
2. On a fresh `reconciliation_audit471_small`, migrate, then execute `php -d memory_limit=128M tests/Profiling/Reconciliation/reference.php 1000`. Save the output JSON as `1000-seed.json` under `AUDIT471_OUTPUT`, close all connections, then rename the audited database to `audit472_1000_seed`. Repeat this process for `10000` and `100000`, using snapshot names `audit472_10000_seed` and `audit472_max_seed` and manifests `10000-seed.json` and `max-seed.json`.
3. Prepare a separate `mixed.php` workload with the same method, naming its database `audit472_mixed_seed` and output `mixed-seed.json`. For the repeat workload, admit the previously completed A fixture once in its disposable database using `mixed.php <initial-run-id>`, write `mixed-repeat-seed.json`, and rename that database to `audit472_mixed_repeat_seed`. Both repeat arms then start from the same authoritative claims and published evidence. Save the source directories under the shared audit scratch root as `seed-1000`, `seed-10000`, `seed-mixed` and `seed` for the maximum fixture. The paired runner copies private synthetic originals into each arm.
4. Run `bash tests/Profiling/Reconciliation/paired-horizon.sh 1000-1 1000-2 10000-1 10000-2 mixed`, then the `mixed-repeat` and `max` pairs. Run one pair arm at a time. The script checks the isolated container labels, recreates the two guard-allowed databases from a single template per trial, and keeps evidence by arm under the output directory. It executes the experimental SQL only in candidate clones. The first repetitions use A then B. The second repetitions and maximum pair use B then A.
5. Run `php -d memory_limit=128M tests/Profiling/Reconciliation/replay-finding.php 12` for the controlled INSERT comparison, `finding-integrity.php` for rollback-only direct write equivalence, and `replay-apply.php` for unchanged production Apply. These scripts use the original benchmark guard and can run separately from Horizon timing.

The reference workload retains the Phase 4.7.1 deterministic credit/USD/scale-two distribution, including every tenth reference missing and a right-side difference every nineteenth row. The maximum fixture uses the existing Prepared 10k shards with bulk canonical/observation population under active constraints. The mixed fixture retains hot repeated references, accepted observations, ambiguity, hold, missing/out-of-window competition and one discrepancy. The repeat includes already-open claims. Evidence-cap boundaries and overlapping same-run and same-purpose work are exercised separately by the experimental PostgreSQL regression.

A snapshot is cloned after preparation and admission, so both arms preserve the same organization, input, run, policy, evidence and source IDs. The comparison hashes every canonical JSON row, in keyed order, across 14 relations. Every synthetic original is also checked against the registered file size and SHA-256 on each arm’s actual private disk. It preserves source values, units, pointers, cutoffs, degrees, samples, bilateral outcomes, accepted and withheld dispositions, original identity, exact claims, revisions and audit details. Only the named wall-clock completion, decision, disposition, execution timing and audit timestamps, and operational delivery/claim counters are omitted. Both arms additionally run the established independent accounting oracle and compare row counts. [Durable comparison utility](../tests/Profiling/Reconciliation/durable-digests.py) · [Paired runner](../tests/Profiling/Reconciliation/paired-horizon.sh)

The replay captures the actual INSERT and run UPDATE from an application page, rolls back the capture, and replays the INSERT with EXPLAIN ANALYZE, BUFFERS, WAL and SETTINGS. It executes the original checkpoint SQL, explicitly validates deferred constraints and rolls back all writes. It alternates A→B and B→A by pair and discards its first two pairs as warm-up. Early and deep samples contain 64 rows and the final partial sample one row. PL/pgSQL function replacement in the B sample transaction is outside elapsed times. The replay includes its first invocation of that function version, while the persistent Horizon B process can reuse PostgreSQL plans. Client elapsed for EXPLAIN includes plan generation and response. Deferred costs are timed separately from INSERT. [PostgreSQL EXPLAIN timing and triggers](https://www.postgresql.org/docs/18/using-explain.html) · [Replay source](../tests/Profiling/Reconciliation/replay-finding.php)

The live probe measures transaction time after BEGIN and commit. Lock-statement latency includes PostgreSQL work and round trip. Lock-result-to-commit is the measured lower bound on the hold period because the database lock is acquired before the statement returns. The three-second lock wait samples miss short waits. Query counts describe client statements within a page. Nested SQL and trigger totals are inclusive and stay separate from their calling statements. Cluster WAL contains only writes on this new server, and its insert LSN delta can include background maintenance. Physical relation growth includes heap, indexes, visibility and free-space maps and TOAST. Result files preserve the peak process RSS, PHP allocated memory, stage timing and queue activity.

## Results

### Controlled INSERT replay

Twelve paired observations per position are reported below. PostgreSQL saw a 64-row Values Scan and a ModifyTable for both full pages in both arms. The row-trigger query changed. Other immediate integrity mechanisms and the explicit deferred check were active. The replay used a populated 100k catalog with an independently prepared 193-pair fixture. p95 is nearest rank, which equals the largest of 12 observations.

| Page            |     Server median / p95 ms A → B |   Median savings | Speedup | Finding guard median / p95 ms A → B |      Client median / p95 ms A → B | Deferred median / p95 ms A → B |
| --------------- | -------------------------------: | ---------------: | ------: | ----------------------------------: | --------------------------------: | -----------------------------: |
| Early 64        | 23.376 / 25.325 → 9.652 / 10.057 | 13.724 ms, 58.7% |   2.42× |     20.957 / 22.794 → 7.409 / 7.687 | 25.744 / 27.879 → 11.807 / 12.166 |  2.036 / 2.224 → 2.066 / 2.267 |
| Deep 64         |  22.668 / 25.283 → 8.831 / 9.073 | 13.837 ms, 61.0% |   2.57× |     20.523 / 22.970 → 6.760 / 6.980 | 25.057 / 27.754 → 11.141 / 11.502 |  2.086 / 3.309 → 2.077 / 2.553 |
| Final partial 1 |    1.012 / 1.667 → 1.024 / 1.328 | −0.012 ms, −1.2% |   0.99× |       0.794 / 1.430 → 0.864 / 1.130 |     2.136 / 3.054 → 2.164 / 2.464 |  1.115 / 1.210 → 1.117 / 1.202 |

Both full arms invoked the immediate guard 64 times. Median ModifyTable buffer hits fell from 1,854.5 to 1,377.5 early and 1,776 to 1,209.5 deep. Both replay arms saw zero shared reads and temporary disk blocks at these medians. Median EXPLAIN WAL bytes were 22,049 → 21,997 early, 22,041 → 22,033 deep, and 418 → 392 on the final row. The one-row page has no material benefit. The explicit deferred probe includes the checkpoint's deferred execution and finding checks and excludes a durable commit flush.

Actual nested statistics in the first controlled 1,000 pair show that the original captured-record `SELECT *` shape executed 4,000 times in A and 2,000 in B. B ran the new combined lookup 2,000 times. The 2,000 remaining reads belong to existing evaluation and proof work. The outer findings statement shape, 32 calls and the independent financial outcome were equal. The optimization reduced repeated database access inside the trigger rather than reducing application SQL statement count.

### Real Horizon paired runs

Timings display A → B. The pair labels show execution order. Savings and speedup use accumulated client INSERT time. Search and active columns are complete Horizon stage and worker times.

| Workload / order | INSERT client s | INSERT saving  | Speedup | INSERT server s | Search s          | Active s          | Target s |
| ---------------- | --------------- | -------------- | ------- | --------------- | ----------------- | ----------------- | -------- |
| 1,000 A/B        | 0.494 → 0.278   | 0.216 (43.7%)  | 1.78×   | 0.425 → 0.219   | 1.539 → 1.209     | 10.492 → 10.656   | 12       |
| 1,000 B/A        | 0.486 → 0.290   | 0.197 (40.4%)  | 1.68×   | 0.423 → 0.226   | 1.429 → 1.294     | 10.339 → 10.731   | 12       |
| 10,000 A/B       | 8.264 → 2.491   | 5.773 (69.9%)  | 3.32×   | 7.599 → 1.858   | 20.468 → 13.504   | 136.741 → 88.092  | 61       |
| 10,000 B/A       | 8.148 → 2.785   | 5.364 (65.8%)  | 2.93×   | 7.474 → 2.168   | 20.741 → 14.757   | 133.487 → 134.377 | 61       |
| Mixed            | 0.508 → 0.292   | 0.216 (42.6%)  | 1.74×   | 0.441 → 0.226   | 1.637 → 1.361     | 6.869 → 8.996     | —        |
| Mixed repeat     | 0.485 → 0.275   | 0.210 (43.3%)  | 1.76×   | 0.423 → 0.215   | 1.474 → 1.200     | 6.454 → 6.147     | —        |
| 100,000 B/A      | 74.142 → 25.381 | 48.761 (65.8%) | 2.92×   | 67.555 → 19.241 | 175.274 → 145.568 | 670.228 → 642.666 | 361      |

Load, Evaluate, Apply, Report and the residual of the active time are shown separately. Service-start wall time includes initial dispatch.

| Workload     | Load s          | Evaluate s      | Apply s           | Report s        | Residual s      | Service-to-terminal s |
| ------------ | --------------- | --------------- | ----------------- | --------------- | --------------- | --------------------- |
| 1,000 A/B    | 0.729 → 0.763   | 1.932 → 1.976   | 5.049 → 5.401     | 0.789 → 0.829   | 0.454 → 0.478   | 13.613 → 13.743       |
| 1,000 B/A    | 0.712 → 0.745   | 1.924 → 2.227   | 5.017 → 5.207     | 0.819 → 0.787   | 0.438 → 0.471   | 13.431 → 13.889       |
| 10,000 A/B   | 7.174 → 7.221   | 38.061 → 33.333 | 62.068 → 25.178   | 5.132 → 5.170   | 3.838 → 3.686   | 139.863 → 91.146      |
| 10,000 B/A   | 7.461 → 7.357   | 37.526 → 41.230 | 58.553 → 62.152   | 5.170 → 5.028   | 4.036 → 3.853   | 136.640 → 137.547     |
| Mixed        | 0.724 → 0.753   | 1.074 → 1.616   | 2.471 → 4.056     | 0.507 → 0.764   | 0.456 → 0.446   | 9.950 → 12.078        |
| Mixed repeat | 0.724 → 0.754   | 2.278 → 2.268   | 0.898 → 0.874     | 0.627 → 0.602   | 0.453 → 0.449   | 9.457 → 9.188         |
| 100,000 B/A  | 76.436 → 74.761 | 98.876 → 98.953 | 233.691 → 230.813 | 50.538 → 56.451 | 35.413 → 36.120 | 674.431 → 646.160     |

Storage growth includes reconciliation and audit relations. Cluster LSN deltas include maintenance; SQL WAL sums are scoped top-level groups. Nested WAL is retained in the evidence and can overlap its caller. Client SQL counts are page statements.

| Workload     | PHP peak MiB | RSS MiB       | Relation growth MiB | Cluster WAL MiB | SQL WAL MiB     | SQL A/B       |
| ------------ | ------------ | ------------- | ------------------- | --------------- | --------------- | ------------- |
| 1,000 A/B    | 52.5 → 52.5  | 85.72 → 84.64 | 3.66 → 3.66         | 6.19 → 17.71    | 6.10 → 6.10     | 2794/2794     |
| 1,000 B/A    | 52.5 → 52.5  | 85.92 → 85.34 | 3.66 → 3.66         | 6.19 → 6.19     | 6.10 → 6.10     | 2794/2794     |
| 10,000 A/B   | 52.5 → 52.5  | 81.72 → 85.88 | 32.15 → 32.33       | 64.59 → 69.79   | 61.13 → 61.09   | 27030/27030   |
| 10,000 B/A   | 52.5 → 52.5  | 85.52 → 80.80 | 32.21 → 32.14       | 70.15 → 62.96   | 61.13 → 61.13   | 27030/27030   |
| Mixed        | 52.5 → 52.5  | 85.73 → 85.75 | 3.88 → 3.86         | 6.66 → 6.58     | 6.48 → 6.48     | 2794/2794     |
| Mixed repeat | 52.5 → 52.5  | 85.95 → 85.78 | 1.33 → 1.34         | 2.84 → 2.84     | 2.78 → 2.78     | 2442/2442     |
| 100,000 B/A  | 54.5 → 54.5  | 82.16 → 85.69 | 318.27 → 321.26     | 811.05 → 814.36 | 748.90 → 769.80 | 269054/269054 |

Lock-result-to-commit records the portion of hold time after the caller receives the lock statement result. Commit tail still includes host/client round trips, deferred checks and durability work.

| Workload     | Page p95 ms       | Search run-lock p95 ms | Apply source-lock p95 ms | Apply commit-tail p95 ms | First Redis wait s |
| ------------ | ----------------- | ---------------------- | ------------------------ | ------------------------ | ------------------ |
| 1,000 A/B    | 182.911 → 192.689 | 42.234 → 35.815        | 190.581 → 213.593        | 89.289 → 100.824         | 2.718 → 2.709      |
| 1,000 B/A    | 187.290 → 184.513 | 38.957 → 36.311        | 197.849 → 197.193        | 91.922 → 91.690          | 2.705 → 2.709      |
| 10,000 A/B   | 396.236 → 140.334 | 64.751 → 39.443        | 453.813 → 136.108        | 396.794 → 68.902         | 2.683 → 2.699      |
| 10,000 B/A   | 385.412 → 392.831 | 62.963 → 46.122        | 449.230 → 457.326        | 390.347 → 398.213        | 2.717 → 2.715      |
| Mixed        | 79.422 → 129.777  | 42.797 → 37.851        | 66.708 → 137.678         | 7.843 → 12.792           | 2.732 → 2.689      |
| Mixed repeat | 85.896 → 86.285   | 42.242 → 37.712        | 15.847 → 15.394          | 2.085 → 2.122            | 2.696 → 2.714      |
| 100,000 B/A  | 78.856 → 78.154   | 55.538 → 52.309        | 89.343 → 74.251          | 27.787 → 14.919          | 2.722 → 2.732      |

### Interpretation

Both 1,000-per-source trials met the 12-second active target in both arms. Both 10,000-per-source trials missed the 61-second target in both arms. Every smaller and mixed pair reduced the measured Search INSERT time. The first 10,000 pair had a large observed end-to-end improvement, but 36.890 seconds of its 48.649-second difference came from the unchanged Apply stage. The second pair erased the end-to-end improvement despite saving 5.363 seconds in client INSERT and 5.984 seconds in Search. This shows why the sustained finding-write effect and total-run variation need separate reporting. [Apply attribution](PHASE-4.7.2A-APPLY-PROFILING.md)

The mixed initial runs both produced 983 matches and 1,966 full claims. The repeat added none and retained 983 previously reconciled inputs per source. The independent totals, report buckets, complete findings and evidence, exact claim/revision rows, audit metadata and file content checks agreed for each paired run.

Both maximum runs produced 85,263 matches, 170,526 full claims and complete bilateral report cursors. All 14 durable relation digests and all 20 original file size/SHA-256 checks agreed. Client INSERT time fell by 48.761 s (65.8%) and PostgreSQL INSERT execution by 48.314 s (71.5%). Search fell by 29.706 s and total active time by 27.562 s (4.1%), from 670.228 to 642.666 s. Neither arm reached the 361-second active target. The new maximum baseline used real Horizon on both sides and is separate from the previously approved 680.652-second maximum observation.

Both maximum runs used 269,054 measured client statements, peaked at 54.5 MiB allocated PHP and had page-transaction p95 below 79 ms. The candidate reduced measured Search lock-result-to-commit p95 by 3.229 ms, with longer individual outliers. No lock waits were observed by the coarse sampler on the maximum pair. The candidate's maximum reference relation growth was 321.26 MiB versus 318.27 MiB. Cluster WAL was 814.36 MiB versus 811.05 MiB. These runs used 85,263 accepted pairs, so they do not qualify the retained 300 MiB exact 100k-pair gate. The one measured maximum pair establishes the observed result under this host and workload. A sustained shared-queue and concurrent-worker performance envelope remains open.

The prototype clears the controlled finding-insert objective and has a measured maximum-run benefit. The review-only migration is warranted for architectural review. Smaller workloads show that an INSERT improvement by itself gives no reliable whole-engine speedup. Production activation, target qualification and remaining Apply changes have their own approvals. [Migration disposition](PHASE-4.7.2A-FINDING-WRITE-OPTIMIZATION.md#review-only-migration)
