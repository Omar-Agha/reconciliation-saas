# Phase 2.6.1 architectural closure review

Phase 2.6.1 starts from the accepted `1a7ebb3` and `f386d68` baseline. This review covers historical replay, the internal Prepared handoff, historical XLSX provenance and targeted resource and worker checks. The existing ingestion architecture, queue recovery and evidence retention controls remain the basis for this assessment.

## Historical evaluator resolution and golden replay

`FinancialEvaluators` is a registry keyed by the persisted validator version. The production registry currently selects version 1 for new requests. Validation workers and retries resolve the exact stored version, and an unknown version fails with the existing `validation_contract` failure code. This uses the existing workflow transitions without a schema change. An archived mapping version and the last successful validation remain readable as historical evidence. The current source defaults participate in new submissions only when the mapping requests them. See [D021](DECISIONS.md#d021--resolve-the-historical-evaluator-explicitly).

The eleven [version 1 golden cases](../tests/Fixtures/Ingestion/financial-replay-v1.php) compare exact output arrays. They cover all three amount conventions, zero and negative zero, amounts beyond IEEE-754 exact integer range, fractional zeros, optional amounts, currency normalization, date-only and offset timestamps, pinned timezone transitions, both Excel date systems, textual identifiers, duplicate identifiers, omissions, empty cells, formula and spreadsheet error markers, and blocking and warning behavior. Existing PostgreSQL tests also cover identifier grouping against published rows and exact repeat-validation outcomes.

An isolated test registry with a distinct test-only version 2 proved that new submissions use the selected current evaluator while existing Prepared and automatically retried revisions retain version 1. Replaying a stored version 2 under a registry that cannot resolve it produced a safe error and left its Prepared evidence intact. Source default edits, template archival and a changed PHP host timezone left historical output unchanged. Version 1 continues to depend on `ExactDecimal`, `FinancialDates`, the stored timezone transitions, version 1 direction, currency and identifier rules, and the SQL grouping semantics in `RepeatedSourceIdentifiers`. A future change affecting those behaviors needs a new evaluator version and bug-compatible dependencies for previously accepted evidence. Refactoring under the same version requires behavioral equivalence.

## Prepared evidence contract

`PreparedImportQuery::page` runs in the active member context and applies the existing Owner/Admin original-evidence permission. The caller begins at source position zero and passes each exclusive `next_position` value back until it is null. The default is 64 rows and the maximum is 128. An extra lookahead row establishes whether another page exists. The first page verifies published row cardinality. Immutable published rows and confirmation make succeeding pages stable across requests. Phase 3 will need an approved worker authorization path if it later consumes the contract without a member request.

The page supplies the organization, source, canonical batch, original verification provenance with filename, format, byte count and SHA-256, pinned parser and publication revisions, each source row ID and position, confirmed successful validation ID and revision, pinned mapping and effective settings, exact evaluator version, confirmation actor and time, and exact interpreted values and diagnostics. The reader requires a Prepared batch with successful matching counts and revisions. It refuses a blocking replay. It derives values from published rows and recorded inputs. Physical original retrieval and re-verification use the separate existing download/evidence boundary. PostgreSQL contains the immutable source and validation evidence, and the reader persists no financial values. This contract has no public route.

## Historical XLSX assessment

The development PostgreSQL connection used a repeatable-read, read-only transaction. The existing local storage adapter copied each original into a private checksum-verified spool. The bounded archive reader inspected the workbook and all 13 related worksheet parts, counting duplicate workbook properties and child markup inside scalar values without retaining cell values. The hardened parser also read the selected worksheet and compared only the record count to the published metadata.

| Check                                                      | Result |
| ---------------------------------------------------------- | -----: |
| Published XLSX batches with originals verified             |      9 |
| Prepared among those batches                               |      5 |
| Ambiguous workbook properties or nested scalar markup      |      0 |
| Affected Prepared batches                                  |      0 |
| Missing, unreadable or mismatched original evidence        |      0 |
| Hardened selected-sheet record counts matching publication |      9 |

All nine records carry parser version 1. Phase 2.6 tightened accepted XLSX structure under that number. The original bytes and the hardened inspection establish the result above. The version field alone cannot identify which version 1 reader behavior produced a historical publication.

For future parser changes that affect accepted input, interpreted source cells or observable parser metadata, assign a new parser version. Preserve existing published cells and provenance. Decide support for each unpublished parser request explicitly during rollout. The mapping fingerprint currently includes the parser version, so review template compatibility across any bump and establish equivalence before reusing versions across that boundary. Phase 2.6.1 proposes this policy without changing the parser version or any historical records.

## XML resource checks

The probe used a dedicated local canary path and an ephemeral loopback listener. An ordinary DOM document load reached the instrumented libxml loader, and a synthetic loopback client reached the listener. These positive controls ran in the same process as the parser checks. The first local canary control needed the canonical macOS path because `/tmp` resolves under `/private/tmp` in libxml. The repeated run passed both controls.

| Defensive fixture                                                  | Setup inspection      | Full parsing                |
| ------------------------------------------------------------------ | --------------------- | --------------------------- |
| Inert declaration in the workbook part                             | `parse_unsupported`   | `parse_unsupported`         |
| Inert declaration in a worksheet                                   | Eligible sheet listed | `parse_unsupported`         |
| External relationship mode on a conventional in-archive target     | `parse_unsupported`   | `parse_unsupported`         |
| Required archive member absent, with a same-name local canary file | Eligible sheet listed | `parse_malformed`           |
| Loopback URL stored as a cell's ordinary text                      | —                     | Exact URL preserved as data |

The negative cases produced zero libxml loader calls and zero connections to the listener. The missing-member case also verified that the parser used the ZIP index instead of reading the available filesystem file. The checked runtime uses libxml 2.9.13. The implementation rejects declarations before constructing its network-disabled XMLReader, avoids entity substitution, rejects external relationship mode and resolves scanned parts only from its checked ZIP index. A durable regression now covers external relationship mode through both parser entry points. Active external entity references and live outside-archive relationship targets remained unexercised. The controls establish the observed rejection paths and the absence of the instrumented events during these runs. Exhaustive parser fuzzing and malformed ZIP differential testing remain outside this assignment.

## Targeted Horizon interruption checks

A temporary application copy used four real Horizon workers, dedicated Redis on loopback port 56461, the separate `reconciliation_phase261` database and private temporary storage. Temporary query listeners signaled from the worker at real application boundaries. This kept the failure injection out of the implementation candidate. A first attempt ended at harness setup because the temporary Blade cache directory was absent. The repeated run used the complete isolated runtime and reached all barriers.

Immediately before termination, Redis showed four reserved jobs. The harness sent SIGKILL to only the four identified Horizon worker processes. PostgreSQL confirmed these before/after results.

| Boundary                                                | Before termination                                                                          | After recovery                                                                                 |
| ------------------------------------------------------- | ------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------- |
| During staged parsing                                   | Two staged rows, zero published, zero parse audits                                          | Original revision, two claims, eight published rows, one parse audit                           |
| During staged validation                                | Pending revision, two staged diagnostics, zero completion audits                            | Original revision, two claims, eight inspected rows and diagnostics, one completion audit      |
| Inside parse publication immediately before commit      | Eight staged rows, zero published, zero parse audits visible to another connection          | Original revision, two claims, eight published rows, one parse audit                           |
| After validation commit and before queue acknowledgment | Passed revision and its one completion audit visible in PostgreSQL, still reserved in Redis | Original revision, one claim, eight diagnostics and one completion audit, with Ready preserved |

Redis redelivered after its retry window and Horizon recorded delivery failures when the jobs exceeded their one-delivery attempt limit. The unfinished PostgreSQL stages were reclaimed by `schedule:run` after the original leases expired. The already-published validation stayed Ready without a second database claim. The probe completed 128 seconds after the kills. This confirms why operators distinguish broker delivery failures from the authoritative batch outcome.

## Capacity check

Repeated the affected 99,999-row, five-column CSV validation benchmark on synthetic data. Validation took 7.857 s versus 7.853 s in Phase 2.6 and retained the same ten invalid rows and diagnostic details. Whole-process peak RSS was 83.8 MiB versus 73.4 MiB. PHP allocator peak remained 51.5 MiB. One run in each configuration does not attribute the RSS difference to the evaluator lookup. Other Phase 2.6 benchmarks were outside this replay change. See the [benchmark methodology](PHASE-2.6-BENCHMARKS.md).

## Approved open deferrals

| Finding                                      | Acceptance before resolving                                                                                                                                                                                                                                          |
| -------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| P26-005 · Production HTTP configuration      | Admit near-limit uploads through the actual reverse proxy, PHP runtime and application limits before production.                                                                                                                                                     |
| P26-006 · Deep-page read performance         | Use representative customer catalogs or measured latency to decide whether to change review-page pagination. Evaluate cursors and narrow projections before adding indexes.                                                                                          |
| P26-007 · S3-compatible storage              | Exercise the configured private adapter against an isolated deployment-equivalent store. Verify streaming, checksum, permissions, error and cleanup behavior before using object storage for customer evidence. Local private evidence remains the development path. |
| P26-009 · Cleanup and operational visibility | Capture scheduler output and verify alerting, meaningful failure detection, cleanup visibility and catalog-scale bounds before production.                                                                                                                           |

Storage durability, backup restoration, retention policy and deployment security remain production readiness requirements. P26-008 is addressed by the version registry, exact replay tests and internal read boundary. The read-only assessment found no local historical originals requiring an audited correction under P26-001.

## Release checks and closure assessment

The final focused suite passed 50 tests and 153 assertions. The complete PostgreSQL suite passed 155 tests and 1,274 assertions. Larastan, Pint on the isolated candidate, Vue type checking and the Vite build passed. The final read-only development query replayed all 29 rows from 10 historical Prepared batches through the new contract. The fingerprint of the batches, rows, validation history, diagnostics, referenced mappings and original-verification outcomes was identical before and after the assignment. All 10 original objects passed verification. The existing AGENTS.md and Horizon edits matched the initial Git diff. See the [Phase 2 status](PHASE-2-STATUS.md#261--architectural-closure-and-historical-replay).

Recommend conditional Phase 2 closure pending architectural review of the remaining XML instrumentation coverage. The evaluator lifecycle, current Prepared evidence, historical XLSX assessment and four live interruption checkpoints are locally verified. The four accepted deferrals remain open as described above. Phase 3 authorization remains a separate architectural decision.
