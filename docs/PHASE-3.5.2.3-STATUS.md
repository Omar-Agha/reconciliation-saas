# Phase 3.5.2.3 status

## Baseline

Customer workflow complete and ready for architectural review and manual customer acceptance. Started on main at approved backend commit aeb02c366bf980c644b69355de357064c99505c6. Inherited 351 PostgreSQL tests and 2,860 assertions. The unrelated AGENTS.md and Horizon and bootstrap provider changes have combined diff SHA-256 bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646.

| Unit                                   | Implementation                                                                              | Verification                                                                                                                     |
| -------------------------------------- | ------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| Customer admission and recovery        | Added confirmation and recovery actions using the existing application service.             | Five scoped Livewire and authorization tests passed with 47 assertions.                                                          |
| Status and publication history         | Added scoped publication pagination, exact-revision previews, and persisted request status. | Chrome verified waiting, active and completed states through Horizon, and the original publication and diagnostics.              |
| Browser acceptance and local procedure | Documented isolated acceptance, safe activation and Import 49 instructions.                 | Chrome completed the synthetic workbook, recovery and browser security cases, with light and 390 px Arabic RTL dark screenshots. |
| Regression and review                  | Completed scope, cleanup and local activation documentation.                                | Focused and full PostgreSQL regression, static checks and frontend checks passed.                                                |

## Customer integration

The import detail adds the parser update, retry, confirmed cancellation and return-to-mapping actions. Visibility reuses the backend admission predicate and role rule. The actions submit the locked server snapshot and do not accept caller-selected parser or profile values. The modal distinguishes mapping corrections, financial file corrections and updates to the parser policy.

The progress panel reads the retained request and uses the existing five-second visible polling while work is pending. A live lease represents an active attempt. A future due time after a released failed claim indicates pending retry or delivery. Published evidence remains addressable throughout. Completion compares actual publication counts and displays skip diagnostics when stored. Layout compatibility compares the exact published signatures through the existing mapping contract.

Publication history emits ten entries per page in descending revision order. A historical publication link scopes by organization, source, import and revision, then applies the existing original-evidence permission. The historical validation continues to identify its original publication. No schema changes were needed.

## Local development activation

1. Check out the Phase 3.5.2.3 commit. Confirm that Laravel is pointing to the intended local database. Back up the database and private storage. Keep `INGESTION_REPROCESSING_ENABLED=false`. Pause ingestion admission, scheduled dispatch and Horizon consumption, and drain writes during the inherited migration write fence.
2. Start local PostgreSQL and Redis if needed with `docker compose up -d postgres redis`. Run `php artisan config:clear`, then `php artisan migrate:status`. Apply pending migrations with `php artisan migrate`. Phase 3.5.2.3 adds no migration. Existing databases on an earlier checkpoint still need the two publication and reprocessing migrations.
3. Set `INGESTION_WORKER_RELEASE` in the local environment to the checked-out Git SHA from `git rev-parse HEAD`. Run `php artisan config:clear`, or rebuild the configuration cache with `php artisan config:cache` if your runtime uses it. Gracefully recycle any old Horizon processes with `php artisan horizon:terminate`. Start `php artisan horizon` or wait for its process supervisor to restart it.
4. Run `php artisan ingestion:parser-capabilities --worker` and match its probe UUID to the worker log. Check the release and parser versions 1 and 2 for the actual worker pool. Start the scheduler with `php artisan schedule:work`, or manually dispatch due work with `php artisan ingestion:parse-pending` and `php artisan ingestion:validate-pending`.
5. Only after capability verification, set `INGESTION_REPROCESSING_ENABLED=true` locally and refresh the web configuration cache. Restart any long-lived web runtime using the old configuration. Release the ingestion write fence. A rollback after a replacement exists keeps the schema and requires a history-aware compatible build. See the [backend deployment and rollback procedure](PHASE-3.5.2.2-STATUS.md#deployment-and-rollback).

## Reprocess development Import 49

1. After local activation, sign in as a verified Owner or Admin in organization 23 and open `/app/23/imports/49`. The recorded baseline is source 19, **7ake shop**, v1 publication 2, five rows and one affected row in its Invalid validation. Confirm the page still matches that baseline.
2. Choose **Reprocess with updated parser**. Review the existing filename, source, publication, parser versions, worksheet and header. Check **I confirm this action** and submit. The registered original supplies the bytes throughout.
3. Wait for **Reprocessing completed**. Expect four financial rows, with position 6 in the skipped sample. Inspect publication 2 and its historical validation from the history links. Download original remains available subject to the existing permission.
4. Choose **Use saved mapping** if a compatible version is listed, or **Configure mapping**. Select **Payment Date** for the date, **Gross Amount** for amount, **CCY** for currency, **YYYY-MM-DD** for the date format and credit for positive amounts. Optionally select **Payment Ref** as the transaction reference. Queue fresh validation and confirm preparation only after it passes.
5. If you choose **Normalize**, the previously verified exact original produces four outcomes. Three materialize and USD 10.123 is rejected for excess precision. The browser fixture for this phase uses supported amounts and expects four materialized transactions.

## Browser acceptance

Chrome used disposable PostgreSQL, a separate Redis and Horizon worker pool, and private QA storage. The actual worker capability probe reported parser versions 1 and 2. New admission was enabled only for the isolated web runtime.

- The synthetic A1:D6 workbook began at parser v1 with five rows and an Invalid validation on position 6. The confirmation showed the original filename, source, versions, original worksheet and header. The active view named the previous publication. A PostgreSQL audit write lock kept the real Horizon attempt open long enough to verify that the browser preview showed the five previous rows while the staged replacement remained unpublished.
- Releasing the lock let Horizon publish four financial rows and one skipped position (6). The same canonical URL and original SHA-256 remained. Chrome opened publication 2 and its prior validation at row 6. The current preview returned only four rows.
- A compatible saved mapping passed fresh validation, prepared the replacement and normalized four materialized transactions. A separate wider styled blank narrowed the publication and showed guidance to configure a new mapping.
- Temporarily moving a synthetic file within private QA storage produced a safe missing-original failure. Restoring it allowed retry. Confirmed cancellation and return to previous mapping kept the base current. An archived source still offered confirmed cancellation. It required restoration before retry or return to mapping.
- Chrome verified Owner/Admin visibility, Analyst/Viewer restrictions, Viewer raw-evidence denial, platform-only denial, foreign record denial, forged source/batch/parser arguments, revoked membership with an open modal, competing and replayed confirmations, disabled admission and the Prepared boundary.
- The screenshots cover English light mode and Arabic RTL dark mode at 390 px, including the confirmation. Chrome measured no horizontal viewport overflow. All screenshots use synthetic data.

The screenshot bundle includes eligible guidance, confirmation, waiting or active context, completion, historical publication and validation, normalized results, failure, archived recovery, and 390 px Arabic views. See [the screenshot bundle](/tmp/reconciliation-phase3523-screenshots.zip).

## Representative query counts

Counts include request authentication, tenant resolution, Filament actions and the existing import and validation sections.

| Captured request                                      | PostgreSQL statements |
| ----------------------------------------------------- | --------------------: |
| Eligible import detail, full request                  |                   107 |
| Active reprocessing poll, Livewire refresh            |                    43 |
| Completion refresh with publication history, Livewire |                    70 |
| Exact historical publication preview, full request    |                    96 |

Publication history and source rows use scoped queries and bounded pages. The existing per-request tenancy and action-rendering overhead remains a Phase 3.6 measurement target. The inherited 680 ms normalization page-write p95 against the 250 ms target and all production release gates remain open.

## Regression and quality

- The final focused Filament, Livewire, reprocessing, historical publication, Prepared and Transactions suites passed 107 tests and 1,345 assertions.
- Full PostgreSQL regression passed 356 tests and 2,907 assertions on reconciliation_test with Xdebug disabled and a 512 MiB PHP CLI limit.
- Serial Larastan, isolated-candidate Pint, Vue typecheck, Vite build, Blade compilation, Arabic JSON catalog, English/Arabic reprocessing key and placeholder parity, and git diff --check passed.

## Preservation and review boundary

Stopped the disposable HTTP and Horizon processes and isolated Redis. Removed the QA PostgreSQL database, temporary router and private QA storage. Development configuration and financial records were outside verification. The three unrelated workspace changes retain their original combined diff fingerprint. New admission remains disabled by default, and Phase 3.6 remains gated on architectural review and manual customer acceptance.
