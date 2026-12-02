# Data sources and ingestion design

## Scope and status

**Confirmed requirements.** Financial evidence is organization-owned, private, traceable to its source, and preserved across retries and corrections. Initial ingestion uses CSV and `.xlsx` files. Customers configure sources, inspect files, map and validate rows, and confirm a dataset for normalization. Invalid rows are reported. Phase 2 ends with prepared input. Phase 3 owns creation of financial transactions. Native integrations, external ingestion APIs, and financial reconciliation are outside Phase 2.

**Approved design.** Phase 2.0 was approved subject to the Phase 2.1 product decisions. Phase 2.1 implements source management. The remaining entities and workflow below describe later assignments. See [Phase 2 status](PHASE-2-STATUS.md) for implementation checkpoints.

## Model and aggregate boundaries

| Concept | Proposed persistence and ownership | Identity and relationships | Lifecycle and retention |
| --- | --- | --- | --- |
| `DataSource` | Implemented aggregate root in Data Sources. Identifies the system or account from which records originate. | Stable source ID in one organization. Future batches and templates reference it. | Active ↔ archived. Owners and Admins can restore the same source. The MVP has no hard-delete operation. Ingestion will block new uploads and confirmation while a source is archived. |
| `ImportBatch` | Aggregate root in Ingestion. Coordinates one exact upload, one selected dataset, parsing, validation, and confirmation. | Stable batch ID scoped to organization and source. Owns file metadata, published rows, validation revisions, and the selected validation pointer. | See [lifecycle](#import-lifecycle). Confirmed batches are frozen. Pre-confirmation cancellation pauses processing and retains evidence. |
| `ImportFile` | Immutable metadata on `ImportBatch` and an object in private storage. A separate table becomes worthwhile if a file must serve multiple independent datasets. | One private object key per batch. Exact content identity is SHA-256 within the organization and source. | Stored before batch registration. No replacement in place. Retain the original bytes with the batch under the approved evidence policy. |
| `ImportRow` | Child record of `ImportBatch`. Preserves source location and the parser's typed, positional representation for audit and validation. | Stable row ID and unique source position within one batch. Validation diagnostics reference the same row. | Written in staging chunks and published when parsing succeeds. Published rows are immutable. Failed staging rows can be regenerated before publication. |
| `MappingTemplate` | Aggregate root in Ingestion. Names a reusable mapping for a single source. | Stable ID with a version series and a name unique within its source. | Active → archived. An archived template remains available in historical batches. |
| `MappingVersion` | Immutable child of `MappingTemplate`. Stores a versioned mapping contract and expected source structure. | Stable version ID and monotonic version number within the template. Validation revisions can reference any eligible saved version. | Publishing an edit appends a version. Retain referenced versions throughout evidence retention. |
| `ImportValidation` | Related record of `ImportBatch`. Stores one mapping submission, its effective settings, diagnostics, and decision summary. | Stable ID and revision number within the batch. References either a saved version or an inline mapping snapshot. | Queued → running → valid, invalid, failed, or cancelled. Retries reuse the same inputs and revision. A remap creates a new revision. The confirmed validation is frozen with the batch. |
| `ImportValidationError` | Related diagnostics record with one bounded issue set per affected row and validation revision. File-level and structural diagnostics live with the batch or validation that produced them. | Identified by organization, batch, validation, and row. | Written during validation and published with that revision. Historical results remain attached to their original evidence. |

`DataSource` owns source identity and defaults. `ImportBatch` owns transitions and the immutable evidence handed to Phase 3. `MappingTemplate` owns the version sequence. The row and validation collections are read and written in bounded pages. An action can enforce the batch invariants without loading the entire aggregate into memory.

## Data source policy

- Use a stable generated ID and a customer-facing name, trimmed and unique within an organization by a documented canonical name key. Renaming a source preserves its ID, history, and upload identities. Use distinct account labels in the names of sources that share a provider.
- Keep classification separate from transport. Classifications are orders, payment provider, bank account, accounting ledger, logistics, financial partner, and other. The source can hold an optional account label, free of credentials. The future batch records `file` as its transport.
- Treat default currency and IANA timezone as optional input defaults. A source may legitimately carry several currencies. Require a deliberate per-row currency mapping or an explicit single-currency mapping for the chosen dataset. A mapped blank currency is an error. Applying defaults resolves and captures their values for the validation revision, so future source edits cannot change that revision.
- External ID reliability remains unspecified until a future mapping binds a field to a source contract. A provider label, transaction reference, row number, or apparent uniqueness in a sample provides insufficient identity evidence. Phase 3 decides the supported identifier policy.
- Archive or restore through `ManageDataSources`, with an audit record. Archived sources stay readable and require restoration before editing. Names remain reserved while archived. Future upload registration and confirmation will check the active state under the same source lock. In-flight parsing and validation can finish, and prepared batches remain available for Phase 3.

## Proposed PostgreSQL schema

Use the Phase 1 conventions for bigint IDs, explicit tenant foreign keys, `timestamptz` event times, stable state codes with checks, and scoped indexes. Every table below carries `organization_id`. These are logical constraints for implementation review.

| Table | Important fields and constraints |
| --- | --- |
| `data_sources` | Implemented `id`, organization, name, generated lowercase `name_key`, classification, optional account label, optional uppercase three-letter currency and IANA timezone, archive actor/time, generated active or archived `status`, and timestamps. Restrictive FKs to `organizations` and archival user, `UNIQUE (organization_id, id)` and `UNIQUE (organization_id, name_key)`. Checks cover trimmed names, classifications, currency syntax, and paired archival fields. |
| `import_batches` | `id`, source, immutable file metadata, uploader/time, transport, state, parser profile/version, published header catalog/counts, current validation pointer, confirmation actor/time, failure code, work revision and lease fields. FK `(organization_id, data_source_id)` → source. Unique `(organization_id, id)`, `(organization_id, data_source_id, id)`, and `(organization_id, data_source_id, file_sha256)`. Server-generated storage object unique per disk. Positive size and valid digest, state and confirmation consistency checks. Index `(organization_id, data_source_id, created_at, id)` and pending work eligibility. |
| `import_rows` | `id`, batch, source record or worksheet row number, optional CSV line span, and bounded JSONB cells keyed by column position. FK `(organization_id, import_batch_id)` → batch. Unique `(organization_id, import_batch_id, source_position)` and `(organization_id, import_batch_id, id)`. Check positive positions. |
| `mapping_templates` | `id`, source, name/key, creator, archive metadata. FK `(organization_id, data_source_id)` → source. Unique `(organization_id, data_source_id, id)` and `(organization_id, data_source_id, name_key)`. |
| `mapping_versions` | `id`, source, template, positive version number, author/time, mapping contract version, structure signature, bounded configuration JSONB. FK `(organization_id, data_source_id, mapping_template_id)` → template. Unique `(organization_id, data_source_id, id)` and `(organization_id, data_source_id, mapping_template_id, version_number)`. Publish under a template lock. |
| `import_validations` | `id`, source, batch, positive revision, submitter/time, mapping version or inline snapshot, effective defaults, validator version, status and row/error counts, last processed position. FK `(organization_id, data_source_id, import_batch_id)` → batch and optional FK `(organization_id, data_source_id, mapping_version_id)` → saved version. Check exactly one mapping origin, valid result codes, and count relationships. Unique `(organization_id, import_batch_id, revision)` and `(organization_id, import_batch_id, id)`. |
| `import_validation_errors` | Row and validation IDs, bounded issue codes with target field, source column, and severity. Composite FKs `(organization_id, import_batch_id, import_row_id)` and `(organization_id, import_batch_id, import_validation_id)` → the row and validation respectively. Unique `(organization_id, import_batch_id, import_validation_id, import_row_id)`. |

Use a composite FK from the batch's current validation pointer to `(organization_id, import_batch_id, id)` on the validation table. Keep the pointer nullable until validation is requested. A transition under the batch lock checks that confirmation references the current, successfully completed validation and the published row set. Use restrictive deletion for evidence relationships and never cascade a source or template deletion into evidence. User FKs follow the Phase 1 account retention conventions. A past actor can be retained as evidence after membership is removed.

## Import lifecycle

| State | Meaning and exit |
| --- | --- |
| `Uploaded` | Private object is durably registered. The operator can inspect structure and confirm file setup. |
| `Parsing` | A frozen parser profile and work revision identify the active parse. Partial rows are staging data. |
| `Awaiting mapping` | The published structure and rows are available for mapping. An invalid validation returns here with its diagnostics. |
| `Validating` | A specific validation revision is running against the published rows. |
| `Ready` | The current completed validation has at least one valid data row and zero blocking errors. |
| `Prepared` | The operator confirmed this exact validation revision. The frozen batch is eligible for Phase 3. This state is terminal for Phase 2. |
| `Failed` | Inspection, parsing, or validation could not finish. An explicit error code and resume stage determine permitted recovery. |
| `Cancelled` | The operator paused an unprepared batch. The work revision is fenced. Resuming the same batch is explicit. |

Every member transition checks the current tenant and permission, including after the out-of-transaction upload stream. Use the existing membership recheck under the organization lock for member mutations, then acquire relevant source and batch locks in that order. Workers coordinate at the batch without acquiring the organization lock from inside a batch lock. Upload and confirmation require an active source. Queue transitions require a committed work revision and a valid worker claim. Cancelling and confirming serialize on the same batch row. A failed stage retains a safe error code and never exposes partial results as completed.

| Transition | Trigger, preconditions, and actor | Transaction and retry behavior |
| --- | --- | --- |
| New upload → `Uploaded` | Member with `ImportFinancialRecords` selects an active source and supplies a bounded file. | Stream to a private per-upload key and compute size and SHA-256, then register the verified write and its audit event in PostgreSQL. Serialize with archival and enforce exact-content uniqueness. A retry resolves the same scoped batch. On registration failure, reclaim the unreferenced object after a safe grace period. |
| `Uploaded` → `Uploaded` | Inspection worker reads the registered object to propose encoding/delimiter/header options or enumerate eligible worksheets. | Persist bounded inspection output under the active work revision. Repeated delivery returns the existing result. Unsafe format or storage failure uses the failure transition. An ambiguous file stays `Uploaded` and requires explicit setup. |
| `Uploaded` → `Parsing` | Import member confirms a supported parser profile, header row, and worksheet where applicable. Successful inspection is required. | Freeze profile and parser implementation version under the batch lock. Commit pending work before dispatch. Duplicate requests using the same profile resume the same parse. |
| `Parsing` → `Awaiting mapping` | Scoped worker reaches a valid end of input within limits. | Publish row count, header catalog, skipped-blank counts, and parse completion under the active lease. Previously committed chunks are only readable after publication. A stale completion has no effect. |
| `Awaiting mapping` or `Ready` → `Validating` | Import member submits an eligible mapping or requests revalidation with a new supported validator version. | Under lock, create one revision for the request, capture configuration, defaults and versions, and atomically set it current. Same-request retries return the same revision. An intentional remap invalidates the earlier readiness and retains its result. |
| `Validating` → `Ready` or `Awaiting mapping` | Scoped worker completes the entire row scan. Zero blocking errors and a positive data row count produce `Ready`. Invalid or empty results return for review. | Publish result, exact counts, and diagnostics with the corresponding state under the active claim. Worker interruption resumes the same revision, never advances to `Ready` on a partial scan. |
| `Ready` → `Prepared` | Import member confirms the displayed validation ID, with review of row counts and warnings. Source remains active. | Lock source then batch. Verify the current validation and record actor, time, and transition audit atomically. Duplicate confirmation of that same revision returns the prepared batch. A stale revision yields a conflict. |
| Active work → `Failed` | Worker verifies an unsupported file, integrity mismatch, resource limit, or exhausted retry budget. | Fail only the work revision that was claimed and record a safe failure code. Transient errors can resume through the retry path. Unsafe or unsupported bytes require a corrected input. |
| `Failed` → previous work stage | Automatic recovery for bounded transient attempts, or explicit retry by an import member. Reuse matching stage inputs. | Fence expired work and correct the lease in a transaction. Preserve the original parser inputs for a normal retry. A setup correction before successful parse explicitly resets staged rows and returns to `Uploaded` under a new revision. A failed validation can resume the same revision or return to mapping for a new one. |
| Any unprepared state → `Cancelled` | Import member stops a batch, including one with active work. | Record the prior stage and audit, invalidate the claim, and keep evidence. Workers exit when they next test the claim. Prepared batches reject cancellation. |
| `Cancelled` → saved recovery stage | Import member chooses to resume the same unprepared batch. Check retained object, stage inputs, and source eligibility. | Restore the last safe checkpoint and issue a new work claim when needed. A repeated upload can link to the cancelled batch. Resumption remains explicit. |

### Queue execution and recovery

Use separate inspection, parsing, and validation jobs. Each operation has a durable batch work revision, stage, attempt count, and a time-limited claim with a fencing token in PostgreSQL. Validation rows also carry their own immutable revision and a committed scan checkpoint. Reuse the Phase 1 Redis/Horizon path and `EstablishTenantContext`. Send only organization, batch, stage and revision identifiers. Resolve all related data inside that organization. Workers act on a narrow committed request rather than carrying a member session or inheriting a platform role.

Acquire claims in short transactions. Stream and validate outside the lock. Commit each bounded write and its checkpoint together after rechecking the claim. Heartbeat while working. A stale worker cannot write, publish a result, or overwrite a failure. Parse retries may restart the selected input stream and converge on the same positional rows. A replayed position must agree with the captured parser profile and stored evidence. A mismatch fails closed. Validation retries resume from the last committed position. Completed work is idempotent and confirmation is a separate short transaction. Phase 2 has no asynchronous transaction-creation stage.

Dispatch after commit. A bounded scheduled recovery query can requeue unfinished operations with missing or expired claims, including work saved just before Redis was unavailable. Budget retries and backoff per stage. Redelivery after a worker crash uses database fencing for correctness. Tune worker and queue settings only after measuring representative workloads. The worker timeout must be shorter than the Redis `retry_after`, and a configured staging workload must fit the applicable worker budget or have a tested recovery path.

## Evidence and duplicate prevention

### Evidence and reproducibility

Retain the original bytes with SHA-256, byte size, detected format, private disk and object key, original filename, uploader, and upload time. Label the original filename as untrusted display metadata. Persist the effective CSV or Excel profile, selected sheet identity and name where applicable, header row, original column labels, parser implementation version, and published counts. Use the logical record number and optional physical line span for CSV with multiline values. Use the actual worksheet row number for Excel, including gaps.

Store the decoded source cells once, by position and type. Numeric cells and identifiers remain strings. Preserve empty cells and absent cells distinctly where the format supports it. Keep CSV whitespace and number text in evidence. For Excel, retain the exact stored numeric lexeme and useful type/style markers for interpreting dates. The original workbook is the evidence for display formatting, formula expressions, and parts outside the selected dataset. Original bytes and published source rows are immutable. Render a source row as inert text for authorized review.

Keep the saved mapping version or inline snapshot, effective defaults, mapping contract and validator versions, exact row counts, diagnostic codes, and the final confirmation reference and actor. Store workflow status, progress, claims, and latest pointers separately from source values. Generate mapped previews and Phase 3 input on demand from pinned evidence and transformations. Keep the ability to reproduce or consume a confirmed mapping when its evaluator changes through versioned evaluators or an explicitly verified migration path. Avoid a second JSON copy of mapped values per source row. Retry staging, previews, upload sniff samples, and temporary extraction files are regenerable.

### Duplicate cases

| Case | Phase 2 behavior | Phase 3 responsibility |
| --- | --- | --- |
| Identical bytes uploaded again | One canonical batch per organization, source, and SHA-256. Return the existing batch and its status to the authorized operator, including if cancelled or failed. Recheck the recorded byte length as an integrity signal. Remapping an unprepared batch uses the same evidence and a new validation. A prepared dataset requires an explicit correction policy. | Protect materialization from repeated handoff. Decide how verified corrections supersede earlier financial inputs while preserving provenance. |
| Repeated execution of one batch | Use the same stage and work revision, idempotent positional writes, revision-level diagnostics, and one frozen confirmation. Different bytes or an unexpected result for the same position indicate inconsistency. | Each accepted source row can materialize at most once under the future normalization policy. Protect that identity with a database constraint. |
| Duplicate-looking rows in one file | Retain every position. Repeated raw row content can be flagged as a warning. A repeated ID declared stable in this source is a blocking conflict pending review. Equal content alone never removes rows. | Apply the approved source identifier semantics and explicit duplicate outcomes. |
| Overlapping exports | Different files keep their evidence and their own batches. Phase 2 can surface candidates from a declared identifier within the batch. It does not claim that cross-batch records represent different transactions. | Check stable external identity in organization and source scope. Preserve all supporting provenance, distinguish a replay from conflicting values, and send ambiguous cases for review. |
| Legitimate records with identical attributes | Accept distinct positions when otherwise valid. Amount, date, and description can support a review signal only. | Keep distinct records when identity or source evidence supports them. Never use a financial-attribute fingerprint as the uniqueness key. |

Hashes are scoped to a source and organization. A filename change has no effect on exact-file identity. Uploading the same bytes to two independent sources is permitted and keeps provenance distinct. The MVP resolves repeated uploads within one source to the canonical batch, including failed batches, which retry in place. Independent identical imports and additional sheet selections from the same workbook and source are outside the MVP.

## Parsing and inspection

Use a bounded inspection job to gather format, available sheets or candidate dialects, and a small sample. It cannot publish data rows. The operator confirms the dataset and header row before parsing. Freeze parser settings after the first successful parse. An incorrectly confirmed structural interpretation requires an explicit replacement policy. A failed parse can correct its setup before publishing evidence rows.

### CSV

- Support UTF-8 initially, with an optional UTF-8 BOM consumed at file start. Validate encoding strictly. Offer an explicit encoding selection only for tested additional encodings if customer files require it. A UTF-16 BOM or invalid byte sequence produces a clear encoding error under the initial policy. Keep the original file.
- Sample comma, semicolon, and tab with quote-aware records. Recommend a delimiter only when record shape gives a clear winner. Require operator confirmation or selection. Support standard doubled double-quotes, quoted delimiters, and quoted line breaks. Configure native `fgetcsv` with an explicit empty escape argument. Establish strict quote framing and record-size bounds before an unbounded allocation can occur. Report malformed quotes and lost record framing as fatal parse errors. [PHP CSV reader reference](https://www.php.net/manual/en/function.fgetcsv.php)
- Suggest the first plausible nonblank header and allow selecting an explicit row, with the skipped preamble reported. Bind columns by 1-based position. Preserve original names, and label blanks and duplicates with their positions. Skip physically empty records and count them at parse time. Rows with explicit field separators, quoted empties, or nonblank text are evaluated and reported. Preserve recoverable row-width errors with source positions so validation can report them.

### Excel

- Support a single selected worksheet per `.xlsx` batch. Enumerate eligible visible sheets and require explicit selection when there are several. Record the selected worksheet relationship and label. Preserve sparse coordinates, inline/shared strings, numeric text, and relevant type information. Sheet selection and layout are part of provenance.
- Handle Excel's 1900 and 1904 date systems explicitly. Use serial dates only for a mapped date field with that enabled input mode. The proposed first version accepts whole-day serials, rejects the fictitious 1900 leap day and out-of-range values, and reports fractional serials as unsupported. Textual dates and timestamps require an explicit format. Never infer a currency, date, or direction from the cell display style alone. [Excel date systems](https://support.microsoft.com/en-us/excel/date-systems-in-excel) · [Microsoft's 1900-calendar compatibility note](https://learn.microsoft.com/en-us/troubleshoot/microsoft-365-apps/excel/wrongly-assumes-1900-is-leap-year)
- Treat formulas as untrusted. Reject formula-bearing header cells when selected, and report a blocking error for mapped formula cells even if a cached result exists. Preserve the fact that a cell was a formula and retain the original workbook for authorized review. Excel error cells in mapped fields are blocking. Ignore formula execution and link resolution entirely. Legacy `.xls`, macro-enabled or encrypted workbooks, and unsupported archive structures produce explicit errors.

### Runtime and limits

Use native PHP CSV functions and a small read-only XLSX adapter around `ZipArchive` and `XMLReader` on the existing PHP 8.4.1+ baseline. Stream selected parts and bound the shared-string index by entries and decoded bytes. Use private temporary storage if a storage stream must be spooled for ZIP access. Prove the supported XLSX subset and exact lexical preservation with fixtures before locking the adapter choice in 2.3. The locked OpenSpout 4.33.0 dependency is already present through Filament, but its XLSX cell formatter converts numeric text through `float`. It would require a proven lexical-value path before being eligible for ingestion. A full workbook library would add capabilities the initial reader has little use for and would still have to pass the same precision and resource tests. [PHP ZIP entry streaming](https://www.php.net/manual/en/ziparchive.getstreamindex.php) · [PHP XML stream reader](https://www.php.net/manual/en/xmlreader.fromstream.php)

| Limit | Provisional starting point |
| --- | --- |
| Upload bytes | Configurable, with an approved default of 25 MiB. Align application, PHP and proxy body limits. Enforce actual streamed bytes. |
| Rows and width | Configurable record limit with an approved default of 100,000 inspected logical CSV records or worksheet rows per selected dataset, including blank records encountered. Limit sparse coordinates before expanding gaps. Up to 128 columns provisionally. Fail explicitly when a limit is crossed. |
| Cell and record size | 8 KiB per decoded cell, 256 KiB per logical record. Enforce limits while reading and decoding. |
| XLSX archive | Up to 512 entries, 64 MiB uncompressed per entry, 128 MiB total expanded data, and 16 MiB decoded shared strings with a separate 100,000-entry cap. Validate archive metadata and enforce actual expanded-byte quotas. |
| Preview and working set | First 50 data records by default, paginated thereafter. Start with batches of up to 500 records within a per-chunk byte budget. Measure database size, worker peak memory, processing time, and retry time near the limits. |

Also bound XML token size, depth, and text accumulation, and set a per-tenant upload rate and outstanding-work budget before release. Validate representative fixtures against worker timeout, staging disk use, memory overhead, and concurrency. The target limits are adjustable after measurement. Never truncate a dataset and report it as fully parsed.

## Mapping and validation

### Mapping contract

A mapping version defines column positions, expected structure signature, required fields, explicit interpretation options, and version number. Compute the structure signature from the ordered header labels and layout, with stable positional identity for duplicate names. A saved mapping applies directly only to a compatible structure. A changed column order or candidate alias is presented for explicit remapping. The saved template name stays stable while edits create new immutable versions. Authorized users can preview an inline mapping before submission. Each submitted validation pins either an eligible saved version or an immutable inline mapping and the effective currency, date/time, and numeric settings used.

| Target field | Proposed Phase 2 rule |
| --- | --- |
| Transaction date | Required. Choose one strict date or timestamp input format or approved whole-day Excel serial mode. Keep date-only values as dates. A timestamp needs an explicit offset or an explicitly selected timezone. Reject impossible dates and ambiguous local wall times without a disambiguation policy. |
| Amount | Required. Choose a signed amount column with sign convention, an unsigned amount with explicit direction codes, or paired debit and credit columns. For the latter, require exactly one populated side or one nonzero side under the selected explicit empty/zero policy. Reject surprising signs and contradictory sides. Preserve input and use exact decimal text throughout. |
| Currency | Required by a mapped per-row column or an operator-confirmed fixed code. Current source defaults are suggestions until captured by the mapping. Validate the code's shape in Phase 2. Phase 3 owns the supported currency set and scales. |
| External ID and transaction reference | Optional, independent fields. Preserve exact text and leading zeros. External ID may support identity under a declared source contract. A reference is available to future matching. Clarify or reject identifier mappings where Excel numeric storage has already lost identifier formatting. |
| Description, settlement reference, direction | Optional when absent from the source, except where direction is required by the chosen amount mode. Store or return only mapped values. Preserve source evidence as received. |
| Gross, fee, and net | Optional exact decimal fields, interpreted under explicit source conventions. An operator selects the primary amount. Phase 2 does not invent a missing amount or silently derive gross or net. Phase 3 defines which supplemental fields are normalized and which relationships it validates. |

Numeric parsing uses a configured decimal separator, optional grouping separator with strict grouping, and a defined sign policy. CSV amount cells must match the declared format. For XLSX numeric cells, read the stored decimal or bounded scientific numeric lexeme through exact string operations. Expanding an exponent requires magnitude and length checks. Reject overflow of parser bounds and ambiguous grouping. Keep original input text as evidence. Currency minor-unit conversion, rounding policy, allowed range, and transaction types belong to Phase 3.

### Validation and errors

| Layer | Scope and examples |
| --- | --- |
| File | Byte size and content, supported type, readable object, matching file size and digest, encryption and archive limits. Unsafe or unreadable files fail the batch with an actionable category. |
| Structure | Dialect/header/sheet selection, valid quote framing, eligible workbook parts, positional columns, row widths, and at least one data row before readiness. Only framing or structural failures that prevent reliable interpretation stop parsing. Row-specific shape errors remain attributable. |
| Mapping | Compatible header structure, valid column references, complete required mappings, and coherent time, number, direction and currency policies. Reject an invalid submission before starting a row scan. |
| Row | Required values, cell type, dates, currency shape, exact decimals, size and contradictory debit/credit data. Report position, field, stable code, severity, and guidance. Avoid storing a second copy of the value. |
| Cross-row | Detect repeated declared stable IDs and report them as conflicts. Repeated raw rows can be flagged without dropping either. Use a scoped PostgreSQL grouping pass over the fixed positional values to avoid retaining all identifiers in worker memory. Repeat the grouping deterministically on resume, and publish final counts only when the full pass completes. |

Use stable codes such as `file.invalid_format`, `structure.unclosed_quote`, `mapping.structure_changed`, `row.invalid_date`, `row.formula_not_supported`, and `row.repeated_source_identifier`. Return paginated diagnostics and exact valid, blocked, and warning counts. For each affected row, persist a bounded issue set with any suppressed detail count. Render original values only on separately authorized evidence views. Preview errors are advisory until a full validation completes.

**Approved confirmation policy.** Preparation is all-or-nothing and its result is immutable. A blocking error prevents confirmation. Operators can correct interpretations through remapping or upload a corrected file with new bytes, then validate again. No row disappears because it failed a check. Partial preparation is outside the MVP.

## Phase 3 integration boundary

Phase 2 ends with a `Prepared` batch, its immutable file and published rows, a confirmed validation revision, and an audit record. Expose a tenant-scoped bounded read of prepared rows to Transactions when Phase 3 is authorized. Every row published to that contract supplies the organization, source, batch and row identifiers, confirmed validation and mapping provenance, source position, parsed date semantics, exact decimal text and direction, currency input, and optional source identities. Historical input can be derived deterministically from the pinned evaluator and evidence. A batch that is still in review is ineligible.

Phase 3 defines its own normalized transaction, currency metadata and exact minor-unit conversion, transaction lifecycle, uniqueness and overlap rules, and normalization execution status. Create future transaction lineage from the imported row and capture the normalization rule version. Replay protection operates in PostgreSQL at the normalization boundary. A Phase 3 error leaves the Phase 2 batch and its confirmation intact so reviewers can distinguish accepted input from financial outcomes. Phase 2 stores no provisional `Transaction` or `Money` records and produces no posting, matching, or reconciliation side effects.

## Security and operations

- Reuse `CustomerAccess`, `TenantContext`, and the existing permission enum. `ManageDataSources` governs source and reusable template writes. `ImportFinancialRecords` governs upload, file setup, inline mapping, validation, cancellation, retry and confirmation. `ViewFinancialRecords` governs source and import history. Original file downloads are restricted to organization Owners and Admins. The separate access policy for preview values and diagnostics needs confirmation before those views ship.
- Check permission in actions and scope lookups on full requests, Livewire actions, and downloads. Validate the source relationship as well as the organization. Composite FKs provide a second boundary for related records. Platform administrators receive no ingestion access by virtue of their platform role.
- Generate private storage keys server-side with tenant prefixes and fresh opaque names. Use a dedicated private Laravel Storage disk without direct serving, starting with local storage. An S3-compatible disk can use the same authorized delivery contract when its driver is approved. Authorize streamed downloads per request and set attachment disposition with sanitized filenames. Protect temporary storage and clean abandoned objects only after proving the committed batch does not reference them. Coordinate cleanup with pending uploads via a grace period longer than the bounded registration window.
- Validate type by allowed extension and actual structure. Treat the upload as untrusted through archive and XML parsing. Reject duplicate or unsafe entry paths, unsupported package parts and external references, and enforce expanded byte and structure limits during reading. Resolve worksheet parts within the archive. Keep external entity resolution, network fetch, macro handling, and formula evaluation disabled. Prefer streaming entry reads over extraction into a shared directory.
- Send identifiers and bounded categorical errors through Horizon and operational logs. Avoid raw cells, filenames, object locations, and signed links in logs, job failures, telemetry or audit payloads. Treat file-related exceptions as sensitive and translate them to safe codes before they reach generic reporting. Labels and previews use normal HTML escaping.
- Use `RecordAuditEvent` and allowlisted metadata for source creation, material edits and archive, file registration and authorized download, template version publication, validation result publication, cancellation, retry and confirmation. Store actor or system label, organization and target IDs, status/counts or reason code. Commit audit records within the critical PostgreSQL state transition. Avoid logging every individual cell or retry heartbeat.
- Retain evidence and referenced mapping versions. Automatic financial evidence deletion is deferred until a formal retention policy exists. Operational cleanup can remove regenerable staging, caches and unregistered orphan uploads. Any future purge must protect frozen batches, transaction lineage, backups, and holds. Product and operations must decide retention durations and deletion authority before production use.

## Customer workflow

| Step | Phase 2 outcome |
| --- | --- |
| Create a data source | An Owner or Admin names the account, sets classification and optional defaults, and maintains its archival status. |
| Upload a file | The user selects an active source. Upload progress and an existing-batch link for identical files are visible. |
| Inspect structure | A bounded sample, encoding or delimiter suggestions, sheet choice, header row and positional columns are available under the relevant permissions. |
| Select or configure mapping | Reuse a compatible saved version or enter an inline mapping. Authorized administrators may publish a new reusable version. |
| Preview mapped rows | Show exact amounts as strings, interpreted dates and currency, and source position. Keep the mapping and parser setup visible. |
| Review validation | Show current status, blocking errors, warnings and exact counts. Offer permitted correction and retry paths. |
| Confirm preparation | Confirm the current valid revision. The application records exactly what was prepared and who confirmed it. |
| Inspect history | Show file metadata and authorized evidence, status, mapping version, and preparation outcome. Financial transaction results and cross-export deduplication become available in Phase 3. |

Implementation scope and verification criteria for 2.1–2.6 are in [Phase 2 status](PHASE-2-STATUS.md).
