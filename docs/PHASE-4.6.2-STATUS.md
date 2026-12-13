# Phase 4.6.2 status

Started from clean HEAD `2a3af38e5032891f009e7a9ed7bbdfbd9d3e88f9`. The previously approved Phase 4.6 checkpoint is `55b201d8dd23c8d1d4350e1357e66359f956fd19`.

| UX                                  | Implementation and verified evidence                                                                                                                                                                                                                                                                                                                                                                                                                |
| ----------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| UX-006 · Date format                | MappingInputs and DateColumnSuggestion inspect the first 12 rows and reuse FinancialDates. Verified native dates on an Excel 1904 workbook, ISO text, mixed cells, ambiguous text, ordinary numerics, time-only Excel formatting, existing templates and explicit choices. Interpreted examples require original-evidence access. Local timestamps that require timezone interpretation and unfamiliar style codes are left for explicit selection. |
| UX-007 · External ID                | Mapping displays the registered identifier meaning and stable identity prerequisites beside the External ID field. Verified the three contract states, the restricted evidence disclosure and the optional ingestion path.                                                                                                                                                                                                                          |
| UX-008 · Source Transactions        | The source catalog exposes independent canonical records, source filtering, exact amounts and references. Owner and Admin retain visibility of trusted IDs. Analyst and Viewer checks cover the table and linked match evidence.                                                                                                                                                                                                                    |
| UX-009 · Import readiness           | ImportReadiness distinguishes exact validation, normalization prerequisites and automatic reconciliation limitations. The same assessment drives the import page and review. A passing validation with warnings uses the explicit preparation confirmation. Verified missing identity prerequisites and a successful validation with an unmapped reference.                                                                                         |
| UX-010 · Preparation review         | ViewImport uses the exact current validation revision and the pinned evaluator for the permitted five-row sample. Chrome returned to mapping, corrected the reference before preparation, and separately prepared a valid import with a warning. Pest checks stale revision rejection and immutable Prepared evidence. Persisted validation exposes counts. The review does not derive full-file amounts from the sample.                           |
| UX-011 · Policy publication         | Chrome published explicit Credit / Credit with named sources and same calendar day. The form presents the fixed financial rules and a forward-delay example. Existing PostgreSQL policy versioning and role checks passed.                                                                                                                                                                                                                          |
| UX-012 · Admission                  | Chrome started with named source periods. Pest verified calendar presets, immediate invalid-range feedback, independent dates, backend limits, the stable request UUID and duplicate submission.                                                                                                                                                                                                                                                    |
| UX-013 · Run overview               | Chrome verified pending and polling behavior, financial results after publication, and a separate failed run with committed matches. The overview gives exact source and unit totals only after publication.                                                                                                                                                                                                                                        |
| UX-014 · Findings comparison        | CustomerFindings retains the 25-row per-source cursor and shows established counterpart amounts and dates. Chrome checked a populated cursor page, a signed discrepancy and actual source filters. Reciprocal rows stay available as evidence from either source, while the report counts each pair once.                                                                                                                                           |
| UX-015 · Matches list               | Chrome followed the linked shared reference, verified source pair, amount, purpose, run and date, and found a later dispute on a populated page. FinancialResults requests current evidence for the bounded page.                                                                                                                                                                                                                                   |
| UX-016 · Historical report          | The report reads sealed comparisons by currency and stored scale. Chrome checked USD and three-decimal KWD, separate signed discrepancy, record-count coverage and an empty report. The PostgreSQL suite covers same-currency incompatible scales.                                                                                                                                                                                                  |
| UX-017 · Finding explanations       | Chrome inspected the discrepancy and ambiguous candidate sample. PostgreSQL coverage also exercises bounded searches, missing references, out-of-period counterparts and commit-time withheld reasons from recorded proof. Cross-tenant and foreign finding identifiers are denied.                                                                                                                                                                 |
| UX-018 · Repeated reconciliation    | Chrome and Pest verified zero newly accepted matches, USD 600.00 previously reconciled per side and links to the original authoritative decisions. Coverage is two of five and two of six by source.                                                                                                                                                                                                                                                |
| UX-019 · Authoritative match detail | Chrome checked paired facts, allocated amount, provenance and later disputed reference evidence. Role checks verify visibility of trusted identifiers. The historical decision and allocations remain on record when current evidence changes or is unavailable.                                                                                                                                                                                    |

## Disposable customer verification

Orders originally passed validation at revision 5 without a reference. Chrome displayed the same warning on import and review, returned to mapping, and prepared revision 6 with the reference bound to column 2. A separate import passed and was explicitly prepared with a missing reference. Both representative source imports normalized through Horizon. Two customer admissions completed through Horizon and the existing scheduler.

| Result                                          |        First run |           Repeat |
| ----------------------------------------------- | ---------------: | ---------------: |
| Newly accepted matches                          |                2 |                0 |
| Newly reconciled participants, both sources     |                4 |                0 |
| Newly reconciled amount per source              |       USD 600.00 |         USD 0.00 |
| Previously reconciled Orders / Stripe records   |            0 / 0 |            2 / 2 |
| Previously reconciled amount per source         |         USD 0.00 |       USD 600.00 |
| Signed discrepancy, Stripe minus Orders         |        USD −5.00 |        USD −5.00 |
| Discrepancy pairs / withheld proposals          |            1 / 0 |            1 / 0 |
| Ambiguous / unmatched records across both sides |            3 / 2 |            3 / 2 |
| Orders unresolved                               |   3 · USD 900.00 |   3 · USD 900.00 |
| Stripe unresolved                               | 4 · USD 1,395.00 | 4 · USD 1,395.00 |
| Authoritative matches / participant claims      |            2 / 4 |            2 / 4 |

The source totals were USD 1,500.00 and USD 1,995.00. The exact discrepancy used the pair with USD 200.00 from Orders and USD 195.00 from Stripe. A separate 88-record, 38-match organization exercised the populated source, finding and match pages, USD and KWD, and later disputed evidence. The active screenshot captured a real committed Horizon claim with a nine-second diagnostic pause outside the worker transaction in the disposable runtime. An empty scope and an execution failure with three committed decisions had their own fixtures.

Chrome verified a 390 px Arabic RTL report in dark mode with document width and scroll width both 390 px. Keyboard focus reached the page link and the preparation modal’s expandable technical details. Seventeen captures are in the desktop artifact folder `phase-4.6.2`, from native Excel date mapping through the repeat report and Arabic mobile view.

## Request measurements

Representative full Chrome requests include Filament routing and tenant access. SQL time sums statements reported by the database client. The populated source, findings and matches measurements return 15, 25 and 15 records, respectively. SQL duration includes the concurrent test load on the same host.

| Screen or interaction                   | SQL statements | SQL time | Response time |
| --------------------------------------- | -------------: | -------: | ------------: |
| Excel date suggestion                   |             14 |  42.9 ms |      165.7 ms |
| Validated import readiness              |             32 | 108.9 ms |      328.8 ms |
| Preparation review                      |             18 |  56.1 ms |      146.9 ms |
| Populated Source Transactions           |             28 | 147.6 ms |      436.6 ms |
| Policy publication form                 |             21 |  77.7 ms |      178.6 ms |
| Admission form                          |             21 |  63.2 ms |      162.9 ms |
| In-flight progress poll, median of four |             15 |  58.8 ms |      173.1 ms |
| Completed run overview                  |             35 | 155.9 ms |      388.5 ms |
| Historical report                       |             31 | 117.6 ms |      289.0 ms |
| Populated findings                      |             30 |  83.4 ms |      233.6 ms |
| Finding detail                          |             39 | 174.5 ms |      391.7 ms |
| Populated Matches                       |             33 |  98.7 ms |      270.7 ms |
| Authoritative match detail              |             44 | 135.7 ms |      308.4 ms |

Active polls use the execution snapshot and make no report or findings reads. The completed response reads existing report buckets. Match list statement counts remained at 33 when moving from two matches to a 15-match page. Bounds apply to the page and stored candidate samples. Phase 4.7 owns maximum-volume performance verification.

## Presentation boundaries

Preparation reuses the bounded pinned sample and existing validation counts. Full-file amount totals are unavailable in that validation projection. The report accounts for records separately by source. An established pair can be inspected from either source, while an ambiguous component stays explainable through the recorded candidate counts and bounded samples. General Prepared mapping correction and evidence enrichment remain separate architectural decisions.

## Quality and retained gates

- The focused customer, Ingestion, Transactions and Reconciliation suites passed 104 tests and 1,507 assertions. The initial customer regression identified a lost ISO form default. Restoring it preserved the saved-mapping workflow.
- Full PostgreSQL and the isolated 128 MiB regressions each passed 478 tests and 4,218 assertions. The test count is the same in both runs. Phase 4.6.1 had 474 tests. Four added customer scenarios and extended assertions cover date detection, preparation readiness, admission periods, exact results and disclosure.
- The first strict 128 MiB run reached the memory ceiling in the group containing eight feature files, at the existing CSV MIME check. Groups of at most four feature files retained the 128 MiB limit and passed the complete suite. The final confirmation-label adjustment also passed its focused 128 MiB readiness case with 40 assertions after the broad runs had passed that file.
- Larastan, Pint, Prettier, Vue typecheck, isolated production build and translation checks passed. The paired PHP catalogs have 565 keys and matching placeholders. Arabic JSON parsed.
- Verification used disposable PostgreSQL, Redis and private evidence storage. A temporary Chrome harness initially used the workspace path for one synthetic upload. The generated object was byte-compared with its fixture and moved to the isolated store. All subsequent requests explicitly fixed the isolated roots. Existing development records, Redis and private evidence were preserved.
- Phase 4.7 retains the 12/61/361-second active targets, maximum-volume Horizon and shared-queue capacity checks, deployment rehearsal, and the six simultaneous worker-loss misses above the 180-second target (worst 183.942 seconds). The uncontended replacement in Phase 4.5 was 98.498 seconds. Inherited commercial gates remain open. [Recovery](PHASE-4.5-RECOVERY.md) · [Roadmap](PHASE-4-ROADMAP.md#retained-commercial-gates)
