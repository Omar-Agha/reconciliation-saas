# Synthetic ingestion QA fixtures

Use these fictional inputs with a test organization in the customer panel. Each fixture uses header position 1. Amounts use signed mode with positive values representing credit unless stated otherwise.

| File                       | Parser and mapping                                                                                                                   | Expected result                                                                                                                           |
| -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------- |
| `orders.csv`               | Comma. Date 1, amount 2, currency 3, optional external ID 4 and description 5. Date `Y-m-d`, period decimal.                         | Ready with three valid rows. Save a version on this source to test reuse.                                                                 |
| `provider.csv`             | Semicolon. Date 1, amount 2, currency 3, optional reference 4 and fee 5. Date `d/m/Y`, comma decimal.                                | Ready with two valid rows.                                                                                                                |
| `invalid.csv`              | Comma. Initially map date 1, amount 2, currency 3. Then explicitly remap date 4 and amount 5 after reviewing the diagnostics.        | First revision has four blocking errors across two rows. The new mapping yields two valid rows and retains the first revision in history. |
| `duplicate-headers.csv`    | Comma. Map date 1, amount 2, currency 4 and optional description 5. Positions 2 and 3 share a label. Position 4 has an empty header. | Ready with two valid rows. The second description is shown as literal text.                                                               |
| `multiple-worksheets.xlsx` | Explicitly choose **Ledger**. Map date 1, amount 2, currency 3 and optional fee 4.                                                   | Ready with one valid row. The amount retains its stored precision.                                                                        |
| `formula-markers.xlsx`     | Choose **Ledger**. Map date 1, amount 2, currency 3 and optional fee 4.                                                              | Three blocking formula issues across two rows. Removing the optional fee binding leaves the required amount formula blocking.             |
| `orders-follow-up.csv`     | Use the same source, parser and saved order mapping.                                                                                 | Compatible saved version. Two valid rows.                                                                                                 |
| `orders-reordered.csv`     | Same source, comma. The original saved version is ineligible. Explicitly map date 2, amount 1, currency 3.                           | One valid row with the corrected mapping.                                                                                                 |

## Run the workflow

1. Start the local web server, Redis, Horizon and Laravel Scheduler using the project README.
2. Sign in as a verified organization Owner or Admin. Create or choose an active synthetic data source.
3. Open **Imports → New import** or **New import** on the source details page. Upload `orders.csv` and configure the parser.
4. Return after parsing and open **Show source rows** to inspect positional evidence. Configure the mapping and optionally save it as a reusable version.
5. Queue validation. Check the revision and counts, then review and confirm the Ready import. Find Prepared evidence in Imports and the source history.
6. Re-upload `orders.csv` into the same source. The UI opens the established Prepared batch. Try the follow-up and reordered files before moving to the workbook and invalid-value scenarios.
7. For permission checks, use an Analyst account for upload and mapping and a Viewer account for metadata and safe diagnostics. Raw previews and original downloads require Owner or Admin access. Repeat the direct URL check from a foreign organization and a platform-only account.

For local diagnosis, `php artisan ingestion:parse-pending` and `php artisan ingestion:validate-pending` run the same dispatchers as the scheduler. Keep Horizon running to process the queued jobs. The optional `php tests/Fixtures/Ingestion/manual/build-workbooks.php` command regenerates the workbook test inputs.
