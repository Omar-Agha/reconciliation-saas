# Phase 3.5.2.1 status

## Baseline and authorization

2026-12-05. Started at approved checkpoint `1bc19479fdf775b078ec8bc89f366ef1e422f02f` on `main`. Inherited 331 passing PostgreSQL tests and 2,635 assertions. The unrelated `AGENTS.md`, `app/Providers/HorizonServiceProvider.php` and `bootstrap/providers.php` changes have a combined diff SHA-256 of `bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646`. Phase complete. This checkpoint covers persistence, first publication, historical reads and verification. Reprocessing admission and promotion are deferred.

| Unit | Implementation | Verification |
| --- | --- | --- |
| Dependency and constraint inventory | Traced migrations, worker writes, retention, validation and Transactions references. See matrix below. | Verified on PostgreSQL 18.7 in the disposable baseline database. The catalog confirmed the eight incoming evidence FKs and the existing guards listed below. |
| Publication persistence and additive backfill | Added the scoped publication table, transactional backfill, first-publication guards, validation references and historical row protection. | Fresh and populated PostgreSQL 18.7 migrations passed. The focused publication and retention tests passed. Historical evidence and replay fingerprints matched the baseline. |
| Initial worker publication and historical readers | Updated parsing, staging cleanup, ingestion readers and normalization evidence readers. | Vue typecheck, Vite build and Blade compilation passed. Historical and current preview authorization passed. Isolated Redis publication and the guarded ingestion, replay and Transactions tests passed. |
| Deployment and final checks | Documented the write fence, bounded backfill, Horizon cutover and compatible rollback. | Full PostgreSQL regression passed 335 tests and 2,723 assertions. Larastan, isolated Pint and frontend checks passed. |

## Dependency and constraint matrix

| Dependency | Pre-change behavior | Cutover requirement |
| --- | --- | --- |
| `import_batches_canonical_file`, immutable original and registered-evidence triggers | The tenant, source and digest identify one canonical import. Original fields are frozen and the import cannot be deleted. | Reference the existing scoped canonical identity and bind publication verification to its immutable original. |
| `published_revision`, `parser_version`, `parser_config`, `parser_metadata`, `protect_published_import_structure`, `import_batches_workflow` | The batch is the sole publication and metadata authority. Its pointer and parser fields freeze after publication. Parsing requires no existing publication. | Reference the immutable publication with the same scope. Verify metadata mirrors. Keep parsing eligibility and pointer freeze. |
| `RunImportParse`, `ImportWorkLease`, parsing retry and cancellation | Revision-scoped staging is claimed and published under the batch lock. Row cardinality, state and audit commit together. | Register the first publication in that transaction. Retain the claim, lease and duplicate delivery checks. |
| `protect_import_rows`, `import_rows_position_unique`, `import_rows_validation_revision` | Inserts require the active parsing revision. Updates are forbidden. Deletes compare the row revision to the current pointer. Row identity and exact positions are also pinned by validation and normalization. | Guard inserts and deletes against any registered publication while retaining the batch lock. Preserve row IDs and indexes. |
| `import_validations_evidence_fk`, diagnostics foreign keys | Validation evidence references the current batch tuple. Diagnostics pin both the validation and its exact source row revision. | Swap only the evidence FK to the publication tuple. Keep diagnostic row and validation references and historical evaluator settings. |
| `StartImportValidation`, `RunImportValidation`, `ConfirmImport`, `protect_prepared_import` | New validation uses current parser metadata and exact rows. Confirmation pins the Passed current validation and freezes the Prepared batch. | Use the registered current publication and retain confirmation and database freeze. |
| `ImportPreviewQuery`, the customer import and validation pages, `ColumnMapping` | Current previews use the batch pointer. Diagnostics resolve exact row IDs. Mapping signatures use batch structural metadata. Raw rows and headers require evidence access. | Resolve metadata from current or validation-pinned publications. Preserve authorization and bounded revision-qualified reads. |
| `PreparedImportQuery`, normalization admission and replay, Transactions history readers | Prepared metadata comes from the batch. Execution FKs retain the batch composite tuple and exact validation. Observations pin exact source rows. | Resolve replay metadata by the confirmed validation revision. Preserve the batch composite key and all Transactions constraints and financial output. |
| Staged-row cleanup, orphan sweep and temporary spool cleanup | Parse claim/failure and cancellation delete only their revision. Unreferenced file cleanup checks the registered original under an object lock. Temporary spool cleanup uses file leases. | Exclude all registered revisions in staging cleanup. File cleanup still relies on the canonical original reference. |

## Metadata authority

| Fields | Authority and compatibility |
| --- | --- |
| Source, original filename, format, private object locator, uploader and registration time | Canonical batch. The registered original and source remain immutable. The publication resolves the original through its scoped batch FK. |
| Original digest and byte size | Canonical original, copied into the publication and verified against the batch under its lock during registration. Backfill copies the immutable values verbatim. |
| Parser version and profile | Before first publication, pending inputs on the batch. After first publication, the publication owns the pinned version and exact configuration. Batch copies are frozen and checked on first publication. |
| Published structure, header, diagnostics and row count | Publication. The count is verified against the revision’s row partition. The original structural header is stored separately as private header evidence. Data cell contents stay in source rows. The batch retains the original JSON structure as a frozen compatibility mirror for the import list, form labels and the existing Transactions database guard. |
| Original evidence verification, publication time and actor | The publication pins verified evidence provenance. The batch verification timestamp is its frozen current mirror. Backfill copies the recorded verification time, including NULL, and uses the publication audit’s timestamp and actor only when one scoped audit matches the stored version and count. Missing or ambiguous audit provenance remains NULL. Missing historical scan diagnostics remain absent. |
| Current selection and confirmed evidence | The batch selects the current revision. Validations pin their own publication. A Prepared batch still freezes the confirmed validation and current revision and retains the Transactions composite key. |

## Deployment and rollback

1. Rehearse on a restored PostgreSQL copy and measure migration time, temporary disk and index size at the deployment’s evidence volume. Arrange an ingestion maintenance window with a write fence. Pause ingestion admission, scheduler dispatch and queue consumption. Drain in-flight writes, including normalization writers and old Horizon workers. Keep writes fenced until the new readers and workers are ready.
2. Apply the migration in its PostgreSQL transaction. It takes SHARE ROW EXCLUSIVE locks on batches, rows and validations during the backfill, then takes stronger DDL locks during trigger and foreign-key cutover. Validation scans and the batch lock upgrade can also delay reads. The migration scans the parsed-audit subset into a temporary indexed lookup, walks published batches in 250-ID keyset pages, counts each published partition through the existing row index and inserts the exact publication metadata. Work per page is bounded, but locks, new data, index writes and WAL accumulate until commit. Audit grouping can spill to temporary disk. Existing financial tables and indexes receive no row rewrite. The permanent addition is one publication row per existing published batch and its scoped primary index.
3. Deploy the history-aware application and recycle every Horizon supervisor and worker before resuming ingestion. Verify the actual workers load the deployed build and support the admitted pinned parser versions. Exercise a synthetic first publication and check the matching batch pointer, row count and single audit. Reconcile scoped publication counts and validate Prepared replay before releasing the fence. An old parse worker cannot complete its legacy batch-only publication write against the new guards.
4. The earlier application admitted v2 work while a stale Horizon worker still used a v1 version guard. It recorded `parse_unsupported` before reading the workbook, and Horizon marked the handled job Completed. An ordinary retry on a compatible worker recovered the unpublished case. Capability enforcement and a distinct parser-version failure remain a later checkpoint. See the [incident record](PHASE-3.5.1.1-INVESTIGATION.md#development-incident).

A migration failure rolls back the transaction. Once publication records exist, keep the schema and roll back using a compatible build. Any rollback after a future second publication must resolve historical publication and evaluator pins. The former single-publication application cannot safely serve that history. The migration refuses to remove populated publication persistence outside the guarded test database.

## Modified files

- Persistence and writes use migration `2026_12_05_001100_register_import_parse_publications.php`, the Ingestion publication, batch, validation and row models, and the parsing, cleanup, validation and confirmation actions.
- Current and historical reads use `ColumnMapping`, `ImportPreviewQuery`, `PreparedImportQuery`, the customer import and validation pages, their Blade templates, and the English and Arabic Ingestion catalogs. Transactions use the publication from `ConfirmedNormalizationInput`, `AttestNormalizationMapping`, `CustomerObservationHistory` and `NormalizationStatusQuery`.
- Coverage lives in `ImportParsePublicationTest.php`, `ImportParsingTest.php` and `CustomerTransactionsTest.php`. The architecture and operation changes are recorded in `DECISIONS.md`, `INGESTION.md`, `IMPORT-REPROCESSING-DESIGN.md` and `TRANSACTIONS.md`.

## Verification evidence

### Migration and historical replay

- Applied all migrations on fresh PostgreSQL 18.7. Created a separate populated baseline using the approved checkpoint's actual CSV and XLSX workers, validations and Transactions code. Cloned that database and applied the single additive migration in 38.53 ms on the small fixture. The three publications used 8 KiB of heap and 16 KiB of indexes. These figures describe the verification fixture.
- Backfilled three publications for four batches. The unpublished batch remained unpublished. The v1 formatted workbook retained its five rows and two Invalid validations. Both the v1 and v2 Prepared imports retained earlier and confirmed Passed validations. The two normalization executions, two financial transactions and two observations retained all records and references. A missing historical audit produced NULL publication time and actor. The other two publications kept their audit time and worker label.
- Compared complete before-and-after record fingerprints for batches, seven source rows, six validations, two diagnostics, 28 audits, normalization executions, financial transactions and observations. All matched. The v1 and v2 Prepared replay and normalization input fingerprints were identical to the approved executable baseline. The source row fingerprint was `29ce15889e0a3fc1095b6dd98b21d3d4`. The two Prepared replay and normalization input SHA-256 fingerprints were `868a8472fa23d299e61ef114dda071705efcb928145dcefd060ec8e10fa0b0b1` and `7cec08e638f74c2e761f86d8fe1b70c65b8878244854f21a646a3a9e004acb25`.
- On a separate clone with a synthetic count mismatch, the migration aborted, left the original validation FK in place and created no partial publication table. A rollback of the good populated clone refused to remove publication history and left the fingerprints unchanged. The test data came from generated fixtures and no development financial records were accessed.
- The historical retention suite seeds an older publication using test-only DDL and restores the protections before making assertions. It exercises historical insertion, modification, deletion, truncation, cleanup and invalid validation associations. Customer requests resolve the old revision and hide raw evidence from unauthorized roles.

### Ordinary ingestion

- An isolated Redis process and real Laravel queue worker delivered first publications from CSV and the synthetic formatted XLSX. V2 published one CSV row and four workbook rows, with blank samples at positions 3 and 6 respectively. Each parse had one publication, a matching current pointer and exactly one audit. There were no failed jobs.
- The guarded ingestion suite includes a v1 version of the formatted workbook, v1/v2 layout compatibility, concurrent claims on independent processes, stale and duplicate delivery, fault injection during staging, publication and audit, retry, fresh validation, preparation and normalization.

### Regression harness

The row-only normalization test used Filament helpers that inspected a serialized Livewire action snapshot and looked for a form schema on a schema-free confirmation. The failure reproduced on the approved baseline. The test now submits the actual Livewire confirmation requests and checks the error bag directly. It still checks action visibility, authorization and persisted execution outcomes.

### PostgreSQL regression

- The focused publication, ingestion, Prepared replay and Transactions run passed 114 cases and exposed one inherited Livewire harness failure. The corrected case passed three consecutive isolated runs with 20 assertions each.
- The focused historical evaluator and parser suite passed 49 tests and 129 assertions. All 166 unit cases passed with 726 assertions.
- Full regression passed 335 tests and 2,723 assertions on `reconciliation_test`. The final run used `XDEBUG_MODE=off php -d memory_limit=512M vendor/bin/pest --compact` after the default PHP CLI cap interrupted the first full run.
- Removed the disposable PostgreSQL databases, the separate Redis process and temporary private storage. The inherited workspace diff fingerprint remained identical.

### Static and frontend checks

Larastan and isolated-candidate Pint passed. Vue typecheck, Vite build, Blade compilation, English and Arabic Ingestion key parity, and `git diff --check` passed.
