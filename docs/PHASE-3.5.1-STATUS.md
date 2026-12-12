# Phase 3.5.1 status

## Baseline and authorization

2026-12-05. Started at approved checkpoint `d31c6fda556fb4388c2a901aff355680afd0c365` on `main`. Inherited 324 PostgreSQL tests and 2,521 assertions. The unrelated `AGENTS.md`, `app/Providers/HorizonServiceProvider.php` and `bootstrap/providers.php` changes have a combined diff SHA-256 of `bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646`.

| Unit                                              | Implementation                                                                                                             | Verification                                                                                                                                                              |
| ------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Review parser and recovery boundaries             | Traced CSV and XLSX decoding, batch publication, validation foreign keys and retry.                                        | Confirmed the historical extra row and matched the actual development import by checksum.                                                                                 |
| Versioned empty-row handling                      | Pinned v2 for new parsing requests, retained v1 and added bounded scan metadata.                                           | Parser fixtures and PostgreSQL verified classification, limits, original bytes, exact positions, legacy immutability, Prepared replay and normalization counts.           |
| Diagnostics, corrected file and identity guidance | Added current diagnostic summaries, source preview indicators, a scoped corrected upload, and English and Arabic guidance. | Filament and Livewire verified role and tenant boundaries, stale submissions, truncation, duplicate upload and original evidence. Chrome verified the customer workflows. |
| Browser and candidate quality                     | Used the actual workbook and an equivalent synthetic workbook with supported amounts.                                      | Browser, focused suites, full PostgreSQL regression, static checks and frontend checks passed.                                                                            |

Phase 3.6 and the inherited release gates remain open.

### ING-002 root cause and recovery boundary

Found a local copy with the reported structure. XLSX decoding yields four typed empty entries for the formatted sixth row. The shared table currently skips only an empty cell array. CSV delimiter-only records likewise produce nonempty cell arrays. The existing validation-evidence foreign key targets the batch's sole published revision, the import status check excludes publication during parsing, and the structure and row triggers freeze published metadata and evidence. The existing retry can switch back to mapping after publication. A second published parsing revision would require redesigning those boundaries and cannot be offered in this checkpoint. Continue independent parser and UX work.

### Versioned implementation

Parser profile v2 excludes financially empty data rows and records a bounded ignored-position sample. Profiles pinned at v1 retain their original publication behavior. Original position checks and row/cell limits run before classification. The mapping signature keeps the same layout version for these two parser profiles and still compares the recorded header and width. A published batch remains immutable.

### Customer UX implementation

The Import pages now project the exact current invalid validation, its complete totals, up to five retained blocking rows, and permitted preview highlights for the ten current source rows. The corrected-file page reuses the upload action and binds an eligible unprepared import to its active source. English and Arabic guidance and source identity examples are in place. Blade compilation passed.

### Affected import confirmed

A read-only development query matched the workbook by SHA-256. Its recorded name is `payments-ingestion-test-2.xlsx`, its parser is v1, and its sole publication is revision 2 with five rows. The current invalid validation reports one affected row. This is a published Ingestion batch awaiting mapping, so the existing safe retry cannot replace its source evidence. A disposable QA source allows an unchanged-file browser acceptance run under the new policy. The development database contained zero synthetic Phase 3.5.1 records.

## Browser verification

Headless Chrome used the real local Laravel runtime, a dedicated PostgreSQL database, Redis, Horizon, and private storage. The due-work commands ran every two seconds in the verification environment.

- Uploaded the unchanged workbook matching the affected development file to a new disposable source. Checked five scanned rows, four published financial rows, and skipped source position 6. The four published rows validated and the import reached Prepared.
- Horizon processed and published all four normalization outcomes. Three materialized and one was rejected under the existing `excess_precision` rule. The original workbook downloaded with the same SHA-256 as the local file.
- A synthetic workbook matching the `A1:D6` structure, with four supported amounts and the same formatted sixth row, materialized all four through the real worker. The positive end-to-end fixture separates the blank-row fix from the precision limit of the original evidence.
- A separate invalid CSV displayed exact totals and correction guidance, navigated to the exact validation and retained source row, showed field markers in an Owner preview, and hid raw values and corrected upload from a Viewer. The corrected file registered new bytes on the same source. The original invalid import retained its diagnostics.
- The identity dialog displayed both examples and practical assurance-field hints. English desktop and Arabic RTL dark mode at a 390 px viewport were exercised. The isolated services were stopped and temporary browser credentials and router were removed after verification.

## Historical and quality verification

- Focused parser checks passed 3 tests and 32 assertions. Historical evaluator golden replay passed 11 tests and 11 assertions.
- PostgreSQL ingestion and historical integration passed 20 tests and 204 assertions. A v1 workbook request still published five rows. Identical bytes reopened that exact batch. Its publication, validation and source rows stayed immutable after a fresh v2 parse. A true v1 Prepared import replayed identically.
- Focused customer Filament and Livewire tests passed 19 tests and 327 assertions. Truncated diagnostics reported exact totals from the validation summary and marked only retained positions. The corrected route rejected foreign sources, Viewers and stale eligible-state changes.
- Full PostgreSQL regression passed 331 tests and 2,635 assertions on the guarded `reconciliation_test` database.
- Serial Larastan, isolated-candidate Pint, Vue typecheck, Vite build, Blade compilation and English/Arabic translation key parity passed.
- The phase includes no schema changes. The original development import remained at v1 publication revision 2 with five rows and one invalid row. The development database contained zero synthetic Phase 3.5.1 accounts, organizations or fixture imports in the follow-up read-only check.

## Manual acceptance

1. Use the updated application, scheduler and Horizon in an isolated QA environment. Create a fresh disposable data source and register row identity for this sample unless provider identity has been independently established.
2. Upload the unchanged `payments-ingestion-test-2.xlsx` file to that source. Select **Payments** and header row **1**. After parsing, expect five source data rows scanned, four financial rows, and source position 6 in the skipped sample.
3. Map **Payment Date** to transaction date, **Gross Amount** to primary amount and **CCY** to currency. For this payment test, use `YYYY-MM-DD` and credit for positive amounts. Optionally map **Payment Ref** to transaction reference.
4. Queue validation, confirm the four valid rows, then explicitly normalize. Expect four processed rows. The supplied bytes currently produce three materialized outcomes and one precision rejection, while the equivalent supported-amount fixture materializes four.

The same-source v1 import remains available for inspection. Recovery by publishing a new revision on that batch requires architectural review. The phase keeps the 680 ms page-write p95 against the 250 ms target, larger workload and queue verification, historical currency and SYP gates, and all outstanding Phase 2 production gates open.
