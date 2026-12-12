# Phase 2.6 ingestion benchmarks

## Workload and runtime

Synthetic uploads used isolated PostgreSQL and local private evidence storage. The machine was an arm64 MacBook Air (MacBookAir10,1), with 8 CPU cores and 8 GiB RAM. PHP was 8.5.12 with Xdebug disabled, Laravel 13.45.0, Docker PostgreSQL 18.7 and local Redis 8.10.3 for the queue runs. PostgreSQL constraints, audit writes and normal application actions were enabled.

The application used its default 25 MiB upload limit, 100,000 positions including the header, 128 columns, 8 KiB cells, 256 KiB records, 64 MiB XML parts, 128 MiB expanded ZIP aggregate, and 45-second parse and validation budgets. The validator used signed amounts, fixed local timestamp format with a pinned IANA zone, exact decimal strings, stable text identifiers, 64-row reads and up to 10,000 retained diagnostic rows. Fixtures cover 5–50 columns, valid data, ten blocking errors and 50,000 repeated blocking errors. XML worksheets streamed from files into the synthetic workbooks.

The serial harness starts its clock before upload. Upload time includes hashing, write and checksum read-back, plus registration. Parse total includes the verified snapshot, extraction, chunk insertion and publication. Validation total includes all reads, checks, computation, diagnostics and publication. Confirmation time measures actor-authorized commit. End-to-end includes workflow transitions and excludes fixture generation and broker delay. macOS `time -l` reports whole-process peak RSS. Storage growth is registered original bytes. Database growth is the difference in allocated bytes across ingestion and audit table, TOAST and index relations, including any retained pages from deleted staging. It is sensitive to PostgreSQL page reuse and concurrent activity.

## Serial application results

Times are seconds. Storage and database growth are MiB. Rows/s divides data rows by elapsed end-to-end time. Invalid results retain all source rows and remain available for correction.

| File | Rows × columns | Result                          | Upload | Extract | Insert | Parse total | Validate total | Diagnostics | Confirm | End-to-end | Rows/s | RSS MiB | DB MiB | File MiB |
| ---- | -------------: | ------------------------------- | -----: | ------: | -----: | ----------: | -------------: | ----------: | ------: | ---------: | -----: | ------: | -----: | -------: |
| CSV  |      1,000 × 8 | Prepared                        |  0.050 |   0.010 |  0.108 |       0.133 |          0.098 |           0 |   0.013 |      0.337 |  2,967 |    78.3 |    1.1 |     0.10 |
| XLSX |      1,000 × 8 | Prepared                        |  0.031 |   0.079 |  0.103 |       0.196 |          0.101 |           0 |   0.012 |      0.380 |  2,632 |    79.6 |    0.9 |     0.02 |
| CSV  |    10,000 × 25 | Prepared                        |  0.067 |   0.162 |  1.234 |       1.450 |          1.160 |           0 |   0.021 |      2.746 |  3,642 |    79.6 |   21.1 |     2.95 |
| XLSX |    10,000 × 50 | Prepared                        |  0.066 |   4.458 |  2.083 |       6.598 |          1.473 |           0 |   0.013 |      8.238 |  1,214 |    58.6 |    7.9 |     1.31 |
| CSV  |     99,999 × 5 | 10 invalid, 10 retained         |  0.126 |   0.957 |  7.317 |       8.395 |          7.853 |       0.034 |       — |     16.428 |  6,087 |    73.4 |   58.0 |     7.23 |
| CSV  |     99,999 × 5 | 50,000 invalid, 10,000 retained |  0.130 |   1.304 |  6.994 |       8.393 |          9.452 |       1.617 |       — |     18.039 |  5,543 |    83.4 |   61.5 |     6.80 |
| XLSX |     99,999 × 5 | Prepared                        |  0.056 |   4.473 |  7.398 |      11.959 |          7.805 |           0 |   0.020 |     19.887 |  5,029 |    64.5 |   63.8 |     1.04 |

A 100,000-data-row file plus its header in each format returned `parse_limit` with no published revision. CSV and XLSX finished in 11.452 s and 13.933 s with peak RSS of 83.8 MiB and 67.7 MiB. The database allocated 58.9 MiB and 56.3 MiB during the two runs. The parser discovers the overage after staging rows and deleting that staging leaves reusable database pages. The originals remain registered for audit.

Phase 2.3 reported 10.73 s CSV and 21.44 s XLSX parsing for 99,999 rows, compared with 8.39 s and 11.96 s here. Its XLSX input was 3.90 MB versus 1.10 MB here, with different worksheets and cell encoding. Phase 2.4 reported 14.79 s and 15.97 s validation on comparable five-column, 99,999-row fixtures with 10 and 50,000 errors. This run took 7.85 s and 9.45 s. These are checkpoint observations on separate runs with their own data and cache state. The results do not isolate the effect of the Phase 2.6 code changes.

## Queue and parallel processing

The Chrome acceptance run used the configured one-worker Horizon execution path. From retained Horizon job entry timestamps, `pushedAt` to reservation was 0.75–2.86 s for parsers and 0.01–2.46 s for validators. Reservation to completion was 0.03–0.18 s and 0.03–0.06 s respectively. The parse sample includes one terminal missing-file job from the initial harness setup. Dispatch was triggered by the registered ingestion commands. The scheduler's minute delay is separate from time on the broker.

For each worker count, four distinct five-column CSV imports containing 10,000 rows each were queued through the recovery commands. Independent Laravel Redis worker processes drained a dedicated queue. Timing started as those processes were launched, after dispatch, and ended when all exited. Then the script submitted validation for each published batch and repeated the exercise. All 12 batches became Prepared with exactly 10,000 published rows and one validation claim each.

| Redis worker processes | Parse drain | Validation drain | Rows/s across both drains | Max worker RSS |
| ---------------------: | ----------: | ---------------: | ------------------------: | -------------: |
|                      1 |     3.043 s |          7.669 s |                     3,734 |       86.0 MiB |
|                      2 |     2.201 s |          2.039 s |                     9,434 |       86.1 MiB |
|                      4 |     1.471 s |          1.413 s |                    13,870 |       82.3 MiB |

The first run's validation had lower throughput than subsequent runs. These single observations include process startup and share database cache and local system resources. The tests establish that each worker count processed the bounded workload. They provide no production scaling estimate. Peak temporary disk space and aggregate worker RSS were not sampled. Independent connection coverage used deliberate lock contention to verify serialization and stale worker outcomes. A latency distribution for lock waits was not collected.

## PostgreSQL plans

`EXPLAIN (ANALYZE, BUFFERS)` ran after `ANALYZE` on the isolated database. It contained over 300,000 published synthetic rows, 10,000 retained diagnostics on one large validation, and a small number of batches, mappings and revisions. Early and deep review pages therefore exercise different access patterns. Typical one-tenant batch tables larger than this fixture and mapping catalogs at scale still need separate measurements.

| Read                                             | Observed plan                                                   |  Execution |
| ------------------------------------------------ | --------------------------------------------------------------- | ---------: |
| Source import history                            | Small scoped scan and quicksort                                 |   0.038 ms |
| Dashboard totals                                 | Small scoped scan and grouping                                  |   0.030 ms |
| Source preview, offset 90,000                    | Parallel scan and external merge sort on full rows              | 169.647 ms |
| Validation row seek, page of 64                  | Primary key index scan and tenant-scope filters                 |   0.295 ms |
| Diagnostic code filter with 10,000 retained rows | Parallel join and top-N sort                                    | 160.979 ms |
| Validation history                               | Small scoped scan and quicksort                                 |   0.038 ms |
| Parsing recovery                                 | Small batch scan and due-time sort                              |   0.034 ms |
| Staging cleanup predicate                        | Tenant/batch/revision prefix of the existing row-position index |   0.117 ms |
| Mapping compatible versions                      | Small scoped join and sort                                      |   0.044 ms |

Adding a redundant explicit parse revision to the deep page still selected a parallel scan and external sort in the exploratory plan. The second run took 303.556 ms under a different cache state. Preserve the existing indexes pending evidence for a position cursor or narrow projection that avoids scanning full cell payloads. A useful comparison would measure late pages and rare diagnostic filters across multiple large batches in one organization.

## Reproduction

Create and migrate a local database named `reconciliation_phase26`. The benchmark refuses the normal development database and any storage outside its dedicated temporary directory. Run from the repository root and keep output from each fresh process.

```sh
export DB_DATABASE=reconciliation_phase26 DB_URL=
export LARAVEL_STORAGE_PATH=/tmp/reconciliation-phase26/storage XDEBUG_MODE=off
php artisan migrate --force
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php csv 1000 8 clean
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php xlsx 1000 8 clean
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php csv 10000 25 clean
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php xlsx 10000 50 clean
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php csv 99999 5 few-invalid
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php csv 99999 5 invalid-heavy
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php xlsx 99999 5 clean
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php csv 100000 5 over-limit
/usr/bin/time -l php tests/Fixtures/Ingestion/benchmark.php xlsx 100000 5 over-limit
```

For queue throughput, use a dedicated local Redis process and queue name. Submit four normal parse requests, run `ingestion:parse-pending` on that queue, then start 1, 2 or 4 instances of `queue:work redis --queue=<dedicated-queue> --sleep=0 --stop-when-empty --timeout=70 --tries=3`. Repeat after requesting validation and inspect the committed batch and audit outcomes. Repeat each measurement on the target infrastructure before choosing deployment limits.
