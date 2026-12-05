# Phase 3.5 status

## Baseline and authorization

2026-12-05. Started on `main` at approved checkpoint `734a7acf5139da28dd2586cbffa7d1a142cda9ec`. Existing local edits in `AGENTS.md`, `app/Providers/HorizonServiceProvider.php` and `bootstrap/providers.php` are outside the candidate. Their combined Git diff SHA-256 is `bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646`. Inherited evidence is 309 PostgreSQL tests, 2,371 assertions, Larastan, isolated Pint, live Horizon and atomic checkpoints and publication. See [Phase 3.4](PHASE-3.4-STATUS.md).

## Units and verification

| Unit | Implementation | Verification |
| --- | --- | --- |
| Review baseline and application boundaries | Reviewed existing customer Filament pages, Ingestion permission and evidence routes, tenant context, exact Money, and Transactions admission, retry and publication boundaries. | Approved HEAD and unrelated changes confirmed. |
| Source registration and Prepared admission | Added role-aware source contract projection, Data Source registration with structured assurance, and a shared Prepared input verifier. Added the Prepared Normalize dialog and existing-service admission. | Filament verified authorized registration, role denial, explicit assurance, exact evidence pins, existing executions and stale and forged arguments. Chrome registered both modes and prepared and admitted CSV through the panel. |
| Run status, history and retry | Added the run resource, separate Prepared status, committed outcome progress, publication summary and links to blocking runs. | PostgreSQL and Filament verified unpublished finalization, source ordering, role and membership checks, stale retry and archived-source recovery. Chrome verified waiting, processing, failure, blocked follower and recovery. |
| Published transactions, lineage and issues | Added the catalog, filters, exact financial detail, accepted lineage and issue views. | PostgreSQL and Chrome verified a compatible overlap, conflict and rejection outcomes, published hold visibility, exact monetary display, canonical and observation pagination, evidence permissions, and Arabic RTL. |
| Browser, regression and documentation | Added English and Arabic workflow translations, focused regression coverage, published access and query documentation, and representative browser screenshots. | Chrome scenarios and request profiling completed. Focused customer checks and integration passed. The full PostgreSQL candidate regression passed after the list-query fix. |

## Browser verification

Headless Google Chrome used local PHP HTTP servers, PostgreSQL 18, dedicated Redis and Horizon, and a disposable `reconciliation_phase35_browser` database and private storage. The production ingestion and normalization due-work commands ran every two seconds in this environment. The development database was preserved. A read-only check found zero synthetic accounts, organizations or imports there.

- Created an active source and registered its stable external identity contract, then uploaded a 175-row CSV using the source-specific page. The panel configured parsing, recorded the stable identifier mapping, completed validation, displayed the exact pinned mapping and confirmed preparation.
- Started the exact Prepared import with explicit attestation and observed the worker or delivery waiting state. Horizon published 175 materialized transactions, including one missing-identifier fallback. The import remained Prepared and the Normalize action disappeared for the existing execution.
- Filtered the catalog by the initial import, opened a canonical detail and inspected its lineage and original evidence preview. The exact primary value `90071992547409.93 USD` and fee `-0.01 USD` displayed intact.
- Prepared and normalized a three-row overlapping export. The result was zero materialized, one compatible observation, one conflict and one rejection. The overlap filter returned exactly one canonical. Both individual issues linked to their related canonical, which independently showed its applicable published hold. A Viewer could see issue totals and eligibility, and restricted identifiers, descriptions, individual issues and evidence links were absent.
- Registered row identity for a separate source. A valid Prepared JPY amount with fractional precision produced a wholly rejected execution and a published result of zero materialized and one rejected.
- Prepared a 36-row retry fixture, a following import and an unstarted import from a separate source. Paused only the disposable Horizon instance. A temporary script, restricted to the disposable database and the exact named retry fixture, acquired a real claim, committed 32 rows through `CommitNormalization`, waited eight seconds so Chrome could observe committed processing, then called `NormalizationLifecycle::fail` with the safe Prepared contract code. The follower displayed the failed predecessor link. Archived the source and confirmed the unstarted import was ineligible. An Analyst retried the same failed execution on the archived source. Resumed Horizon and observed publication of both the retried head and the released follower. The script did not update execution state directly.
- Checked empty catalog, light desktop, and Arabic RTL in dark mode at a 390 px viewport. The Arabic detail retained the exact amount and stayed within the viewport. The Arabic catalog and run issue details rendered successfully. Chrome rechecked the catalog and run-history links after the query optimization.

Earlier browser attempts stored three synthetic originals on the shared local filesystem because the HTTP launch inherited a different storage path from the workers. All three imports belonged to the disposable database. Moved those exact objects into isolated storage after verifying their recorded checksums and pinned the temporary web router to the disposable storage path. Verification then ran with shared isolated storage between HTTP and Horizon. Successful browser imports and publications used the normal application actions and workers. Shut down the disposable services and removed the temporary failure and request profiling instrumentation after verification.

## Query and pagination evidence

Measured actual Chrome requests and inspected PostgreSQL `EXPLAIN (ANALYZE, BUFFERS)` on an isolated dataset of about 212 canonicals. The stable catalog cursor uses civil date and transaction ID. Run history uses request time and execution ID. Accepted lineage and issues use observation ID with 15 visible rows and one sentinel row. The catalog query selected a 16-row first page in 0.953 ms in one replay. The accepted-overlap filter used a semi join and the observation outcome index, returned one distinct row and took 0.770 ms in the same replay. The existing scoped execution indexes and hold indexes were available. Small fixture plans chose sequential scans and bounded sorts in some branches. These timings describe the fixture and do not establish capacity for large tenants or hot histories.

| Request | Before | After | Transactions SQL after |
| --- | ---: | ---: | ---: |
| Catalog, 15 visible records | 169 | 49 | 1 |
| Catalog, overlap filter | 65 | 57 | 1 |
| Transaction detail with lineage | 52 | 52 | 5 |
| Run history | 73 | 49 | 1 |
| Run detail with published issues | 71 | 71 | 7 |
| Prepared import with published run | 154 | 123 | 12 |

Counts include the customer panel shell and membership checks. Replacing generic per-row View actions with navigation to independently authorized detail routes eliminated repeated authorization queries for each displayed row. Prioritizing the existing run lookup and using the direct scoped execution reference for retry reduced Prepared page overhead. The remaining fixed Prepared request overhead is measurable and can be evaluated with active polling and heavier histories in Phase 3.6. No migration or additional index was introduced.

## Quality and remaining gates

- Focused customer PostgreSQL and Filament/Livewire checks passed 15 tests and 150 assertions. The targeted Transactions and customer ingestion PostgreSQL integration passed 76 tests and 987 assertions.
- Full PostgreSQL regression on the final candidate passed 324 tests and 2,521 assertions using the guarded `reconciliation_test` database and a process-local 512 MiB limit.
- Corrected ambiguous joined primary keys at resource binding. Preserved historical offset projection semantics and surfaced ambiguity separately in the customer detail.
- Larastan passed in serial debug mode because the sandbox rejected its parallel worker socket. Isolated-candidate Pint, Vue typecheck, Vite build, Blade compilation and English/Arabic translation key parity passed.
- Retain the 680 ms page-write p95 against the 250 ms target, larger workload and hot-key history benchmarks, shared queue capacity and contention verification, formal operational remediation for unrecoverable source heads, authoritative historical currency coverage targeting 2000-01-01, SYP denomination exclusion and every outstanding Phase 2 production gate.

The verified Phase 3.5 candidate is ready for architectural review. Phase 3.6 awaits separate approval.
