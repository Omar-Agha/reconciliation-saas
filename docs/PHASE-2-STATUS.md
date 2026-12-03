# Phase 2 status

## Baseline and scope

Phase 1 was architecturally approved as stated in the Phase 2.0 brief. The verified application baseline is `5b81727`. At the start of this assignment, `HEAD` matched that commit and `AGENTS.md` contained an existing uncommitted recovery-guidance edit. The historical Phase 1 verification record lists 24 passing Pest tests. That suite was run during Phase 1.

Phase 2.0 design was architecturally approved subject to the Phase 2.1 product decisions. Phase 2.1 is approved at `69f40a1`. Phase 2.5 is the active assignment. Phase 2.4 was architecturally approved at `c83213e`. Phase 2.3 was architecturally approved at `dba65a6`, subject to the mapped formula rules. The existing `AGENTS.md` edit remains outside this assignment. See [Ingestion design](INGESTION.md) for the design and [Roadmap](ROADMAP.md) for the boundary with Phase 3.

## Verification checkpoints

| Assignment | Implementation | Verification |
| --- | --- | --- |
| 2.0 Context and baseline review | Design work only | Verified by inspecting Git, the project documents, scoped membership and role checks, audit metadata conventions, migrations, storage configuration, Redis/Horizon configuration, and the locked spreadsheet dependency. |
| 2.0 Model and lifecycle | Draft documented | Checked proposed entity ownership, relationship keys, stage transitions, and resumable work against the existing tenancy and queue conventions. |
| 2.0 Parsing, mapping, validation and security | Draft documented | Compared PHP reader APIs with the installed runtime and inspected the locked XLSX formatter. Documented exact-value, provenance, resource, validation, and tenancy controls. |
| 2.0 Implementation checkpoints and documentation integration | Approved with product decisions | Verified local links and anchors, Markdown table shape and whitespace, all six checkpoints, all eight lifecycle states, and matching scope across the roadmap, architecture, domain and decisions. |
| 2.1 Data source domain and management | Complete, ready for architectural review | Additive migration applied. Focused Pest 11 passed, 91 assertions. Full Pest 35 passed, 271 assertions. Pint, Larastan, route listing, and Chrome customer workflows passed. |
| 2.2 Private files and batch lifecycle | Complete, ready for architectural review | Additive migration applied. Focused Pest 17 passed, 154 assertions. Full Pest 52 passed, 426 assertions. Pint, Larastan, route listing, concurrent upload, fault recovery, live Horizon and Chrome original download checks passed. |
| 2.3 CSV and XLSX parsing | Architecturally approved | Additive PostgreSQL migration, parser and lifecycle checks, live Horizon and both 100,000-record benchmarks passed. |
| 2.4 Mapping and validation | Architecturally approved | Additive migration, focused and full Pest, static checks, live Horizon and both validation benchmarks passed. |
| 2.5 Filament workflow | Verified, ready for architectural review | 119 PostgreSQL-backed tests, static checks, production build, and Chrome scenarios A–G passed. |
| 2.6 Integration and security verification | Conditional, awaiting architectural review | 139 PostgreSQL-backed tests, 1,203 assertions, Chrome, Horizon, scheduler recovery and bounded capacity runs. Deployment-specific and interruption-matrix gaps remain. |

## 2.1 · Data source domain and management

- **Scope and dependencies.** Tenant-scoped source creation, settings, listing, archive and restore, with a customer Filament resource. Reuses Phase 1 permissions and audit.
- **Deliverables and database.** Add the Data Sources module, the `data_sources` migration, a source factory, audit actions, and application tests. Use tenant and normalized name keys, constrained classifications, nullable defaults, and archival metadata.
- **Invariants.** A stable source belongs to one organization. Renames preserve identity. Defaults never force single-currency behavior. Archive preserves sources and blocks future preparation under the policy.
- **Required tests and acceptance.** PostgreSQL tests verify name uniqueness within an organization, independent names across organizations, role denials, scoped lookups, and one audit event per committed archive. Application actions create, rename, and archive synthetic sources and expose scoped history. Record actual changed files and checks here when done.
- **Exclusions.** File uploads, ingestion screens, provider-specific settings and external connectors. The approved 2.1 brief brings the customer data source resource into this assignment.

### Phase 2.1 implementation log

- Baseline inspected at `5b81727`. The Phase 2.0 documentation and `AGENTS.md` recovery guidance were already uncommitted. The existing Compose services are healthy and the local Laravel health endpoint returned HTTP 200. No development data was reset.
- Database and domain checkpoint. Added the additive `create_data_sources_table` migration, `DataSource` model, classification and status enums, and `DataSourceFactory`. PHP lint passed. The local PostgreSQL migration applied as batch 2 and all five existing migrations remain applied. Direct constraint coverage will run with the focused suite.
- Application operations checkpoint. Added `ManageDataSources` and four allowlisted `AuditAction` cases. Writes use the existing membership recheck and an organization-then-source lock order. Repeated archive or restore requests leave the existing state and audit history intact. Integrated operation and audit tests are pending.
- Authorization checkpoint. Added `DataSourcePolicy`, `DataSourceQuery`, policy registration, and persistent customer tenant middleware for requests and Livewire. PHP lint and the existing customer route listing passed. Role and route denial checks will run with the resource and focused suite.
- Customer resource checkpoint. Added `DataSourceResource` and four Filament pages for listing, creating, viewing, and editing. Added classification and status filters, search, archive and restore actions, and form-aware validation feedback. Artisan registered all four customer routes. Browser and role verification are pending.
- Automated verification checkpoint. `tests/Feature/DataSourcesTest.php` passed 10 tests and 81 assertions against `reconciliation_test`, including database checks, cross-tenant access, role restrictions, and audit rollback. The complete suite passed 34 tests and 261 assertions. Pint and Larastan passed. The browser check is still in progress.
- Browser recovery checkpoint. Livewire replays persistent middleware before component actions run, so the initial middleware scope ended too early for the source form. The resource now uses `CustomerAccess` around each policy check, query and action. Repeating browser and suite verification for this change.
- Final verification. Chrome passed owner creation, invalid-timezone feedback, details, administrator editing, search, both filters, archived read access, refusal to edit an archived source, and restoration. Chrome verified viewer read-only access and denied access from the foreign organization and platform accounts. The added Livewire regression case passed, bringing the focused suite to 11 tests and 91 assertions and the full suite to 35 tests and 271 assertions. Pint and Larastan passed. All four customer routes are registered. Browser writes used synthetic data on the preserved local development database.
- The implementation and approved product policy are reflected in `docs/INGESTION.md`, `docs/ARCHITECTURE.md`, `docs/DOMAIN.md`, `docs/DECISIONS.md`, and `docs/ROADMAP.md`. External ID reliability remains deferred until a mapping can bind it to a column. Phase 2.1 has no outstanding acceptance blocker. Phase 2.2 awaits authorization.

## 2.2 · Private files and batch lifecycle

### Phase 2.2 implementation log

- Context reviewed. Phase 2.2 will use the existing membership checks, source locks, PostgreSQL audit transactions, and queue tenant middleware. The storage boundary will verify a private object before registration and coordinate cleanup through a per-object PostgreSQL lock. Browser work is limited to the authorized download endpoint.
- Domain and database checkpoint. Added `ImportBatch`, its factory and enums, and the additive `create_import_batches_table` migration. Defined canonical digest uniqueness, the tenant-qualified source foreign key, protected original metadata, and the pending integrity check index. PHP syntax checks passed. Migration and direct constraint checks are pending.
- Private storage checkpoint. The additive migration applied successfully. Added the private `ingestion` disk, configurable byte limit and orphan grace, and `EvidenceStorage`, `EvidenceDigest`, and `ValidateOriginalUpload`. PHP syntax checks passed. Upload-level XLSX checks read ZIP directory metadata. CSV record and encoding validation remain in 2.3.
- Upload and canonical registration checkpoint. Added `UploadImportBatch`, its new/reused result, policy/query classes, and upload audit action. A verified private write precedes registration. The PostgreSQL unique constraint resolves duplicate inserts, and the per-object lock and reference check govern compensation. PHP lint passed. Fault and concurrent upload tests are pending.
- Workflow and recovery checkpoint. Added `ManageImportBatchLifecycle`, the actual `VerifyImportEvidence` job, due-work dispatch, and orphan cleanup commands. Revision checks fence cancelled work, and retry verifies the retained object before returning the same batch to Uploaded. PHP lint passed. Scheduler and recovery tests are pending.
- Retrieval checkpoint. Registered `import-batches.original` and both console commands. Added permission checking, a verified temporary download stream, sanitized attachment filenames, private cache headers, and audit attribution. Browser verification and denial tests are pending. Upload remains an application operation for the later customer workflow.
- Automated testing checkpoint. Added `tests/Feature/ImportBatchesTest.php` and its independent upload-process fixture. The first run passed the PostgreSQL contention case and the injected storage and registration failures. The remaining assertion compared a cache-control directive Laravel removed. The endpoint and assertion now use `private, no-store`. Removed two redundant checks reported by Larastan. Reruns are pending.
- PostgreSQL and static verification checkpoint. Focused Pest passed 17 tests and 154 assertions. Full Pest passed 52 tests and 426 assertions. The concurrent test observed both private candidates while the two independently connected processes overlapped, verified cleanup skipped the locked candidates, and then verified one canonical object, batch and creation audit. Pint and Larastan passed. All seven migrations are applied in local PostgreSQL. Browser and live worker checks are pending.
- Chrome verified original attachment bytes and private response headers for Owners and Admins, with denials for Analyst, Viewer, foreign-organization and platform accounts. The long-lived local Horizon worker had been booted before the private disk was configured and recorded an unreadable-evidence failure. Reloading the local worker and verifying recovery is in progress.
- Final verification. After the local Horizon reload, an authorized retry restored the same synthetic failed batch at a newer revision. A fresh synthetic batch passed its queued integrity check on the running Redis/Horizon path, with its verified time recorded and pending due time cleared in PostgreSQL. The only new HTTP route is the original attachment. The local database was preserved.
- Updated the Ingestion, Architecture, Domain, Decisions, and Roadmap documentation. Recorded the managed orphan and storage failure windows, the approved role split, and deferred parser checks. There are no outstanding Phase 2.2 acceptance blockers. S3-compatible deployment and Phase 2.3 format verification remain future work.

- **Scope and dependencies.** Register a bounded file for an active source. Add private downloads, the initial batch lifecycle, durable queue scheduling and recovery, cancellation and scoped idempotency. Depends on 2.1 and approved duplicate, storage and download policies.
- **Deliverables and database.** Add the Ingestion module, `import_batches` with immutable file metadata, stage, attempt and lease fields, private storage actions, and audit entries. Set up after-commit dispatch and a bounded recovery command or scheduler task. Use a test worker callback to verify the scheduling and fencing contract before parser jobs exist.
- **Invariants.** A verified upload has one private object and a scoped exact-file identity. State transitions and audits agree. A rolled-back registration or stale claim cannot publish a batch result. An active claim cannot survive explicit cancellation.
- **Required tests and acceptance.** Verify that different sources can register equal bytes, racing identical uploads within a source converge, foreign downloads fail, storage failure leaves no registered evidence, and a pending operation requeues after a dispatch gap. Demonstrate exhausted retries, cancellation and explicit resume. Use the actual dedicated PostgreSQL database for constraint tests.
- **Exclusions.** Worksheet extraction, row persistence, mapping, validation logic, and customer panel screens.

## 2.3 · CSV and XLSX parsing

### Phase 2.3 implementation and verification

| Unit | Implementation | Evidence |
| --- | --- | --- |
| Baseline and dependency | Recovered `c6c4793` and preserved the existing `AGENTS.md` edit. Chose native PHP ZIP/XMLReader and strict CSV tokenization. | The locked OpenSpout 4.33.0 fixture returned a rounded float for the stored decimal and normalized scientific notation. Both readers retained the fixture's large integer value. Composer platform requirements passed. |
| Database and domain | Added `2026_12_03_000600_add_source_row_publication`, `ImportRow`, tenant-qualified FK, unique positions, staging revision keys and PostgreSQL immutability triggers. | Applied only the additive migration to the existing PostgreSQL database. The dedicated test database exercised tenant linkage and published row and metadata immutability. |
| CSV extraction | Added explicit comma, semicolon or tab and header profiles, bounded UTF-8 tokenization and exact positional strings. | Fixtures covered BOM, Unicode, quoted multiline cells, decimal lexemes, leading zeros, empty and missing fields, malformed quotes and limit violations. |
| XLSX extraction | Added single visible sheet selection, sparse typed cells, exact number lexemes, style and date-system hints, and inert formula markers. | Fixtures exercised selection, shared and inline strings, numeric precision, formula cache suppression and header rejection, workbook structure, ZIP expansion and XML security limits. |
| Security and resource limits | Reused evidence verification and parsed the same locked private snapshot. Added configurable parser limits and an hourly lock-aware spool sweep. | Missing and same-size corrupt originals failed safely. A snapshot fixture verified permissions and reclaiming an abandoned spool while preserving held and recent files. |
| Lifecycle and authorization | Added setup inspection, import-authorized start, cancellation and profile-aware explicit retry. Redis transports tenant/batch/revision IDs. PostgreSQL owns state and claims. | Role, platform separation, archive and cross-tenant cases passed. Live Horizon published synthetic batch 9 in one attempt with two rows. `schedule:list` showed minute dispatch and hourly spool cleanup. |
| Publication and recovery | Bounded staging followed by atomic batch metadata, revision, state and audit. Fixed lease and attempt token guard each write. | Independent PostgreSQL processes covered duplicate delivery, an expired live worker, forced termination and cancellation. Fault injection covered partial inserts, audit rollback, and exhaustion followed by explicit retry. |
| Test and analysis | Added format fixtures and PostgreSQL workflow tests without changing earlier tests. | Focused suite passed 40 tests with 182 assertions. The complete suite passed 92 tests with 608 assertions. Pint and Larastan passed. |
| Performance | Ran two synthetic five-column files, each with 100,000 inspected records including the header. | CSV and XLSX each produced 99,999 published rows within the 45-second application budget. Measurement details follow. |

### Performance verification

Measured on one local Apple Silicon development process using PHP 8.5.12 and Docker PostgreSQL 18. The workload used varied synthetic references, decimal amounts, dates, currency labels and descriptions. The extraction column excludes time spent committing row chunks. The processing total includes snapshot verification, insertion and publication. Maximum resident memory is from macOS `time -l`. PHP allocator peak was 52.5 MiB for each run.

| Format | Original bytes | Extract | Insert chunks | Total processing | Peak RSS | Published rows |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| CSV | 6,177,774 | 2.97 s | 7.68 s | 10.73 s | 69.3 MiB | 99,999 |
| XLSX | 3,898,392 | 14.03 s | 7.29 s | 21.44 s | 79.2 MiB | 99,999 |

### Acceptance and remaining limits

The Phase 2.3 acceptance criteria passed. The customer interface remains scheduled for Phase 2.5.

Setup discovery is a read-only application action for structural hints. Persisted customer previews remain a later interface concern. The fixed lease replaces a worker heartbeat and restarts unpublished extraction on recovery. A process kill can leave private snapshots until an hourly sweep and staging until the next eligible lease claim. These windows preserve published and original evidence. The measured workload used representative narrow files and a single worker. Concurrency capacity, wider high-byte workloads and S3-compatible deployment measurements remain Phase 2.6 checks. Phase 2.4 requires separate architectural approval.

## 2.4 · Column mapping and validation

- **Scope and dependencies.** Manage source-specific templates and immutable versions. Provide inline mapping, previews and full validation, diagnostics, and explicit batch preparation. Depends on 2.3 and approval of the mapping contract, error policy and Phase 3 boundary.
- **Deliverables and database.** Add `mapping_templates`, `mapping_versions`, `import_validations`, and `import_validation_errors`. Add the batch's current validation reference and confirmation metadata. Add actions, stable diagnostic codes, and fixtures covering both file formats.
- **Invariants.** Preserve applied mapping/defaults and prior results. Confirmation binds the current complete validation and published evidence. A failed or invalid revision cannot be prepared. Legitimate duplicate-looking rows remain distinct.
- **Required tests and acceptance.** Verify stale template and column-order changes, currency defaults, amount column modes, date/number/direction policy, formula errors, repeated declared IDs, and retained exact decimal text. Test storage-level cross-tenant references, remap history, scan retries, cancellation and stale confirmation. Confirm a valid mixed-currency fixture, report invalid rows without silent loss, and demonstrate the prepared-input contract without creating transactions.
- **Exclusions.** Financial normalization, overlap resolution across files, partial preparation, matching, and Filament screens.

### Phase 2.4 implementation log

- Baseline reviewed at `dba65a6`. The canonical fields and three amount modes are documented in INGESTION.md. Mapping and validation will use the existing tenant permissions and batch work fencing. Verification units cover schema and mapping, exact decimal/date and formula behavior, queue and publication, confirmation, PostgreSQL concurrency, live Horizon and performance.

### Phase 2.4 performance verification

Each synthetic five-column dataset contained 99,999 published source rows and one header. Validation ran in a fresh PHP 8.5.12 process against local Docker PostgreSQL 18. The configuration used signed decimals, local timestamps with a captured IANA zone, and declared stable external IDs. The predominantly valid file had ten intentionally malformed amounts. The invalid-heavy file had 50,000. Database time sums reads, lease checks, diagnostic writes and publication. Diagnostic time is the portion of database time for transactions that write detail. Peak RSS is measured with macOS `time -l`. PHP allocator peak was 44.5 MiB in both runs.

| Dataset | Evaluator | Database | Diagnostic writes | Total validation | Peak RSS | Valid | Invalid | Retained details |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Predominantly valid | 4.59 s | 10.16 s | 0.04 s | 14.79 s | 74.6 MiB | 99,989 | 10 | 10 |
| Invalid-heavy | 4.82 s | 11.12 s | 1.95 s | 15.97 s | 76.1 MiB | 49,999 | 50,000 | 10,000 |

Both runs reported the exact expected blocking error totals. The invalid-heavy run flagged truncated diagnostic details. These measurements exercise the default row envelope on representative narrow inputs. Wider files and multi-worker deployment throughput remain Phase 2.6 checks.

### Phase 2.4 acceptance and limitations

All mandatory Phase 2.4 checks passed. Validation restarts interrupted scans from the immutable parsing revision after the database lease expires. Pending diagnostic staging is private to the worker before cleanup and republication. Local timestamp interpretation uses captured 1900–2199 transitions, with DST ambiguities rejected. Excel serials support whole days. A correction or replacement policy for Prepared evidence and customer screens remain assigned to later reviews. Phase 2.5 awaits separate authorization.

## 2.5 · Filament ingestion workflow

- **Scope and dependencies.** Extend the customer source management delivered in 2.1 with the workflow from file upload through preparation and history. Depends on the approved actions and persistence from 2.1–2.4 and the raw-evidence access policy.
- **Deliverables and database.** Add Customer panel resources and pages, scoped progress and diagnostics, and the authorized download entry point. Reuse tenant-scoped actions and read models. No planned schema changes.
- **Invariants.** Navigation and server-side authorization agree. The UI shows the exact source position and current validation revision, and names preparation distinctly from financial normalization.
- **Required tests and acceptance.** Exercise permitted and denied Filament actions with actual roles. Verify organization switching, guessed page or action IDs, escaped previews, a successful CSV or XLSX flow, invalid-row review, and historical mapping display. Direct requests, Livewire actions, and downloads apply the same authorization.
- **Exclusions.** Platform access to evidence, normalized transaction screens, financial reports, and provider integrations.

### Phase 2.5 implementation log

- Baseline `c83213e` and the existing unstaged `AGENTS.md` edit verified. Phase 2.5 units cover authorized reads, navigation/upload, the saved-batch workflow, templates, validation and confirmation, dashboard and source views, automated checks, browser QA, and synthetic fixtures. Raw previews will use the existing Owner/Admin evidence permission. Other members retain metadata and safe diagnostic access according to their existing roles.

- Navigation and upload. Registered eight customer import and mapping-template routes on installed Filament 5.12.4. Added the source-pinned and global upload forms, actor-scoped temporary disk, canonical duplicate redirect, and hourly orphan sweep.
- Parser and processing. Added on-demand worksheet and delimiter inspection, header selection, and visible-page polling from committed batch state. Reused the Redis/Horizon dispatchers and backend retry and cancellation operations. Archived sources retain history and hide actions requiring an active source.
- Preview and mapping. Added Owner/Admin source and advisory mapped preview queries, position-based inline mapping, and the saved-version selector. Added version and archive management through existing actions.
- Validation and confirmation. Added paginated historical revisions, exact totals and truncation messages, safe filterable diagnostics, and exact-revision review. A browser screenshot exposed stale action buttons after confirmation. State changes now redirect to the canonical detail page, and Chrome verified that Prepared retains only its read actions.
- Source details and dashboard. Added tenant-scoped source counts, recent imports, filtered histories, mapping links and permission-aware onboarding actions.
- Fixtures and verification. Created eight synthetic inputs and a reproduction guide. Focused Pest passed 10 tests with 150 assertions, including the final archived-source checks. The full dedicated PostgreSQL suite passed 119 tests with 1,005 assertions. Pint, Larastan, Vue type checking and the Vite production build passed. Route and scheduler listings and actual Redis/Horizon execution were verified.

### Phase 2.5 browser verification

Chrome exercised the actual customer UI on isolated synthetic development records. The browser submitted the same signed Livewire requests as a customer. The registered pending-work dispatchers delivered committed jobs through local Redis to an active Horizon worker.

| Scenario | Verified result |
| --- | --- |
| A · CSV | Uploaded from source details, selected the delimiter and header, parsed, mapped, previewed, validated and confirmed. The Prepared import appeared in source history. |
| B · XLSX | Selected Ledger explicitly from a multi-sheet workbook. Horizon parsed and validated it, and confirmation recorded Prepared. |
| C · Correction | Invalid dates and amounts appeared as blocking diagnostics. Confirmation was unavailable. Remapping and revalidation succeeded, while the first outcome remained readable in history. |
| D · Mapping reuse | Created a reusable version during mapping. Applied it to the compatible follow-up. The reordered file offered no compatible version. |
| E · Duplicate | Re-uploaded the same bytes. The browser opened the same Prepared batch and retained its evidence and workflow state. |
| F · Authorization | Owner completed the workflow. Admin saw source evidence and downloaded the original bytes. Analyst could upload but saw metadata only for evidence, then became read-only after switching tenants through the menu. Viewer saw metadata and was denied upload. Foreign and platform-only accounts were denied the tenant URL. |
| G · Resumption | Left a Parsing batch, returned through Imports, and observed its persisted stage before Horizon completion. The visible page refreshed to the next saved stage. |

Captured the mapping dialog, Prepared import, blocking diagnostics, source history, and customer dashboard. The development database was preserved. The [manual fixture guide](../tests/Fixtures/Ingestion/manual/README.md) provides the eight synthetic source files and their expected mappings and outcomes.

### Phase 2.5 acceptance and operating limits

All mandatory Phase 2.5 checks passed. Phase 2.5 awaits architectural review before Phase 2.6.

Source previews are capped at ten rows per server page. Advisory mapped previews evaluate five rows on demand. Diagnostics reflect the retained detail limit and carry the full totals. Browser upload limits also require matching PHP and HTTP request-size configuration. Production-load integration, wider workbook coverage and deployment-specific storage tests remain Phase 2.6 work. Preparation remains the Phase 3 input boundary.

### ING-001 · Mapping version form

- Reproduced on `dde9be6` in Chrome using the synthetic `multiple-worksheets.xlsx` import. The transaction date, amount, currency and `Y-m-d` selections were visible but absent from the Livewire submit snapshot and updates. Filament reported all four fields required. The newly added PostgreSQL regression failed before the fix with four required-default errors. The previous test supplied those defaults explicitly and masked the problem.
- The publication action mounts with an empty mapping schema. Selecting an import renders its fields without hydrating their state. Native select values synchronized, but the deferred JavaScript selects lacked initialized state paths and their displayed choices did not reach the server. Inline mapping fills its schema on mount and saved mapping uses a static selector. The existing `AGENTS.md` and Horizon-related edits are outside this work.
- The batch selector now clears the previous draft and fills the keyed mapping schema. The original regression passed after hydration was added. Chrome still showed old column labels on a batch switch, so the child layout is also keyed by batch ID to remount the column controls. Browser and broader automated verification continue below.
- Fixed Chrome run passed on the synthetic XLSX. Switching to the reordered CSV cleared the controls. Required errors blocked the empty mapping. Returning to XLSX and submitting the selected positional fields published a version. The Livewire request contained the three selected bindings and the hydrated date format. The focused PostgreSQL suite passed with 13 tests and 191 assertions, including draft reset, subsequent version publication, foreign import rejection, role checks, inline mapping, and compatible and incompatible template reuse.
- The version published in Chrome was confirmed in PostgreSQL with the expected positional bindings and `Y-m-d` setting. The full PostgreSQL suite passed with 122 tests and 1,046 assertions. Larastan passed in serial mode. Pint passed on the changed PHP files and on an isolated copy of the complete commit candidate. The working-tree Pint run flagged only the pre-existing Horizon provider and provider registration edits. ING-001 acceptance checks passed. Phase 2.6 remains outside this work.

### 2.5.1 · Customer experience refinement

- Started from the approved `a356281` baseline. The verification units are the mapped sample and diagnostics, shared mapping forms, persisted processing feedback, pinned history and screen consistency, PostgreSQL regression, and Chrome screenshots in both themes. Existing local edits are outside this work.
- Implemented a five-row tabular preview using the evaluator's existing results and diagnostic codes, with repeated issues grouped by field and affected rows listed. Completed the shared mapping form guidance, format examples and conditional controls. No financial evaluator, schema or access policy changed. Focused verification pending.
- Import details now distinguish work awaiting a claim, an active lease, and waiting for another attempt. A delayed label describes the available timestamps without failing work. Parsing has no separate original request or completion timestamp. Before a claim, queue delivery cannot be distinguished from waiting for dispatch. A live lease establishes a persisted claim. Historical validation and confirmation display pinned bindings against that batch's published headers for original-evidence roles. Reusable template history displays positions because a version does not preserve its source batch ID.
- Chrome exercised valid and invalid samples, all three conventions, historical validation and queued parsing in light and dark modes. Verified the scrollable preview at 412 px, published a new template version, confirmed it was absent for a reordered layout, and queued validation with it on a compatible import. Captured seven screenshots per theme and one mobile screenshot in `/tmp/reconciliation-phase251-screenshots.zip`.
- The full PostgreSQL suite passed with 126 tests and 1,129 assertions. Coverage includes repeated diagnostics, absent and empty cells, condition switching, pinned labels, role restrictions, retry presentation and the existing compatibility and immutability checks. Larastan, frontend typecheck, and the production build passed. Pint passed on an isolated copy of the complete candidate. Working-tree Pint flagged only the pre-existing provider edits. Phase 2.5.1 awaits architectural review.

## 2.6 · Integration and security verification

- **Status.** Conditional following review against `959b890`. The unstaged `AGENTS.md`, Horizon provider and provider registration edits are developer-owned and remain preserved. See the [release review](PHASE-2.6-REVIEW.md) and [benchmark report](PHASE-2.6-BENCHMARKS.md).
- **Verification units.** Record the unchanged PostgreSQL and runtime baseline. Trace authority, financial evidence, parsing limits and recovery from the actual implementation. Remediate confirmed issues with focused regressions. Verify worker and scheduler behavior with isolated data. Measure capacity, verify the customer workflow, and assess the Prepared handoff in a dedicated review.
- **Baseline verified.** The dedicated PostgreSQL suite passed 126 tests and 1,129 assertions. Larastan in serial mode, frontend type checking and the Vite build passed. Working-tree Pint failed only on the two developer-owned Horizon-related PHP files. Docker PostgreSQL 18.7 and Redis 8.12.0 were healthy. Development migrations through `2026_12_03_000700` were present. The scheduler listed all three minute recovery commands, daily orphan cleanup and hourly spool and temporary upload cleanup. The sandbox denied direct local connections, and approved local commands reached the services. Created and migrated the separate `reconciliation_phase26` database for synthetic integration and capacity checks.
- **Discovery.** Traced tenant and platform authority, object registration and download snapshots, parsing and validation claims, published evidence, and the application and PostgreSQL confirmation guards. Targeted work identified in XLSX structural validation, scheduler crash recovery and the database's original-evidence deletion guard. Historical input is immutable, and deployment-specific S3 and future evaluator compatibility require explicit verification.
- **Remediation implemented.** `WorksheetCell` and `XlsxParser` reject ambiguous scalar content and date-system metadata, and cap collected relationships. `routes/console.php` uses a three-minute mutex for the minute recovery sweeps. The additive `2026_12_03_000800` migration protects registered originals from direct batch deletion. Added focused parser, financial boundary, scheduler and independent PostgreSQL process tests. No historical evidence or configured processing limits were changed. The parser and deletion regressions failed against the baseline and passed after the fixes. The scheduler regression passed for all three sweeps.
- **Integration and measurement verified.** Chrome passed source-pinned CSV upload, explicit XLSX worksheet selection, dashboard and reload, duplicate upload, invalid-to-valid remapping, compatible saved mapping reuse, original read-back and tenant role/switching checks. Redis 8.10.3 and actual Horizon processed the browser jobs against the isolated database. The migration was verified on a separate copy of development PostgreSQL with 29 batches, 600,047 source rows, 19 validations and 265 audits before and after. Both 99,999-row files and the 10,000-row, 50-column XLSX passed within bounds. Both 100,000-data-row files correctly hit the inclusive header/record limit. One-, two- and four-worker Redis runs completed four 10,000-row imports at each worker count. Detailed timings and query plans are being recorded.
- **Live recovery verified.** The isolated queue probe observed lost Redis delivery before claim and a failed dispatch after commit. Both requests stayed pending in PostgreSQL. A restarted Horizon processed them after real `schedule:run` recovered the expired reservations and an abandoned 179,999 ms Redis scheduler mutex. Both batches reached Prepared with 250 published rows each. The measured scheduler probe ran for 190 seconds including the deliberately abandoned mutex. Work state was preserved across broker loss and restart. Local browser timings and worker throughput are in the benchmark report.
- **Final verification.** The repeated full PostgreSQL Pest suite passed 139 tests and 1,203 assertions. Focused Pest passed 74 tests and 543 assertions, including 42 unit tests and 150 assertions. Larastan, the complete isolated Pint candidate, Vue type checking and the production build passed. The first full final run passed 138 tests and hit one undefined audit enum name in the new concurrent-publication assertion. The passing rerun used the existing `MappingVersionCreated` event. Independent Horizon checks processed the unsigned CSV and paired XLSX mappings, retrieved matching original hashes, verified exact interpreted values, and delivered both jobs again after Prepared without changing rows, state or audits. Remediation commit `1a7ebb3` contains the targeted code, migration and verification fixtures.
- **Gate limitations.** The S3 adapter and a suitable local endpoint were unavailable. Production HTTP sizing, real-worker termination at every individual lifecycle boundary, full parser fault instrumentation, and deployment load still need targeted verification. Approve historical evaluator version resolution and the proposed handoff before authorizing Phase 3. Phase 2 stays conditional.

- **Scope and dependencies.** Verify the completed Phase 2 workflow and measure operating limits on the target development or pre-production stack. Depends on 2.1–2.5 and representative files and workload expectations.
- **Deliverables and database.** Add integrated fixtures and required regression tests, then record operational guidance for limits, recovery, error handling and storage cleanup. Start with the schema from the preceding assignments. Any integrity issue found needs its own targeted migration and regression evidence.
- **Invariants.** Concurrency and delivery failures converge. Evidence remains within its organization and survives archival and retries. The platform surfaces safe metadata and actionable errors.
- **Required tests and acceptance.** Run the full PostgreSQL-backed Pest suite, static analysis, and customer browser flows. Exercise scoped authorized downloads, tampered tenant and source IDs, invalid archive limits, malformed inputs, replay, worker recovery, and a bounded workload near the proposed limits. Record actual memory, queue latency, database/storage use, and completion and retry times, then approve or adjust operational limits. Capture the results before declaring Phase 2 complete.
- **Exclusions.** Production deployment, Phase 3 persistence, reconciliation, and commercial functionality.

## Outstanding product decisions

| Resolve before | Decision needed | Proposed default |
| --- | --- | --- |
| 2.2 | How should a prepared dataset or selected sheet be corrected? | One canonical batch per source and checksum is approved. Failed work retries in place. Any replacement of prepared data requires an audited correction policy. |
| 2.2 and 2.5 | Who can inspect full rows and diagnostics? How long are raw files, rows, validation outcomes, and audit events retained? | Original downloads are restricted to Owners and Admins. Automatic evidence deletion is deferred until a formal retention policy exists. |
| 2.3 | What Excel date inputs and concurrent workloads matter for launch? | UTF-8 CSV and one selected XLSX sheet per workbook and source. Configurable defaults are 25 MiB and 100,000 records. Verify with representative fixtures. |
| 2.4 | Which date, amount and direction conventions are required? | All-or-nothing, immutable preparation is approved. Use strict formats and explicit currency and direction. |
| Phase 3 | Which identifiers can be guaranteed unique by each source, and how should overlapping statements or conflicting values be resolved? Which currency codes and precisions are supported? | No deduplication by amount/date alone. Confirm source identity semantics and currency metadata before normalization. |

## Phase 2.0 progress log

- Context review completed. Confirmed the available `ManageDataSources`, `ImportFinancialRecords`, and `ViewFinancialRecords` permissions, the explicit job tenant context, and the PostgreSQL transaction and audit patterns. Created this checkpoint. The approved application and pre-existing `AGENTS.md` edit are preserved.
- Model and lifecycle drafted in `docs/INGESTION.md`. Reviewed the distinction between an immutable upload, a published row, a validation revision, and a retryable worker claim.
- Parsing, evidence, replay, validation, security, and Phase 3 handoff documented in `docs/INGESTION.md`. Confirmed the PHP stream functions exist on the installed runtime and identified the locked OpenSpout reader's numeric conversion. Parser feasibility and workload tests are assigned to 2.3 and 2.6.
- Planned all six implementation checkpoints with database changes, verification, exclusions, and decision dependencies. No runtime blocker was encountered for the design assignment. Implementation is gated by architectural approval.
- Updated `docs/DOMAIN.md`, `docs/ARCHITECTURE.md`, `docs/DECISIONS.md`, and `docs/ROADMAP.md` to reflect the proposed preparation boundary and implementation sequence. Recorded Phase 1 approval in the roadmap. Final documentation consistency check is pending.
- Completed the documentation consistency and Git scope checks. `HEAD` remains `5b81727`. The changes for this assignment are limited to the six Phase 2 documents, and the existing `AGENTS.md` edit remains in the working tree. Application tests and benchmarks are pending their implementation checkpoints. Phase 2.0 awaits approval, and 2.1–2.6 remain unstarted.
- Mapping and validation schema drafted. The additive migration adds source-scoped templates and immutable versions, validations tied to one published parse, bounded diagnostics, and a tenant-qualified current validation pointer. PostgreSQL guards completed and confirmed evidence. Migration execution is pending.
- Positional and financial contract. Added structural signatures and mapping validation, including mutually exclusive amount modes and explicit source-default selection. Added exact decimal and date interpreters with captured local-time rules. Fixture checks are pending.
- Mapping operations and row interpretation. Added audited template creation, version publication and archive, immutable mapping/result models, and safe diagnostics. Required and optional mapped formula cells and spreadsheet error cells now block validation. Exact text is preserved for identifiers. Integration and fixture checks are pending.
- Validation submission and confirmation. Added immutable effective snapshots with request-key idempotency, exact-current confirmation under source and batch locks, and cancellation/retry for published evidence. Queue execution and verification are pending.
- Validation execution and publication. Added durable scheduled dispatch and tenant-scoped jobs using the existing lease columns and shared claim logic. Bounded scans stage only diagnostic codes, retain exact counts, and publish status, outcome, and audit together. Added paginated safe history and diagnostic reads. PostgreSQL execution and verification are pending.
- Applied the additive migration to local PostgreSQL. Exact decimal, date, and amount-mode unit fixtures passed 5 tests with 44 assertions. Added PostgreSQL coverage for compatibility, effective defaults, formulas, summaries, tenancy, preparation and transactional audit rollback. The focused feature suite is pending.
- Added independent PostgreSQL-process coverage for active and expired leases, worker termination, cancellation, duplicate submissions and concurrent confirmation. Diagnostic writes and audit failures have fault-injection tests. Verification is pending.
- The first focused PostgreSQL workflow suite passed 7 tests with 120 assertions. It verified blocking mapped-formula outcomes, warning-only readiness, safe diagnostics, scoped authorization, and audit rollback. The extended concurrency suite and release checks are running next.
- Extended focused checks passed 17 tests with 245 assertions, including independent process concurrency and stale-token recovery. The full suite identified an earlier test fixture that inserted Prepared without evidence. The fixture now uses the real workflow, keeps all earlier assertions, and adds a direct database rejection assertion. Both benchmark datasets completed with exact totals. The final focused suite passed 17 tests with 245 assertions. The full suite passed 109 tests with 855 assertions. Pint and Larastan passed. Horizon processed synthetic validation 3 in one Redis-delivered attempt and the authorized confirmation placed batch 12 in Prepared. The registered schedule includes minute validation dispatch.
