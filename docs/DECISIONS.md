# Architecture decisions

## Decision status

Requirements come from the project brief. Phase 1 was architecturally approved at application baseline `5b81727`. Phase 2.0 was architecturally approved subject to the product decisions in D015. Resolve each open question before the assignment that depends on it.

## D001 · Modular monolith and business ownership

**Status** — Adopted. Phase 1 uses the module layout for Identity and Access, Tenancy, and Audit.

**Decision** — Keep one Laravel application and PostgreSQL database. Give each business module ownership of its state and write operations. Use conventional Laravel entry points for the web interfaces and infrastructure, with application actions and domain services inside the owning modules.

**Rationale** — One application supports atomic financial operations and a manageable deployment. Explicit ownership gives the team a way to evolve each workflow independently.

**Alternatives considered** — A flat Laravel structure offers a smaller starting tree but leaves ownership implicit as workflows grow. Microservices require distributed coordination and are outside the requested architecture.

## D002 · Organization-scoped data and separate privileges

**Status** — Adopted for Phase 1. Shared PostgreSQL uses application authorization and structural constraints. Row-level security remains a deployment design option.

**Decision** — Use shared PostgreSQL tables keyed by `organization_id` for tenant-owned data, with tenant-qualified relationships enforced by compatible composite keys and foreign keys where applicable. Derive request context from authorized membership and establish job context from persisted organization-scoped work. Keep platform authority independent of membership. Routine platform operations use operational metadata and aggregated usage. Financial access requires an explicit tenant authorization path.

**Rationale** — Users can work across organizations through individual memberships. Tenant-qualified relationships prevent a class of cross-tenant associations even when an application write supplies an incorrect ID.

**Alternatives considered** — Schema-per-tenant and database-per-tenant offer stronger physical separation with additional migration, provisioning, and worker complexity. PostgreSQL row-level security is a possible extra layer. Its value depends on how application roles, database connections, maintenance, and job scope are managed.

## D003 · Interface boundaries and stack selection

**Status** — Adopted for Phase 1. Runtime versions are locked. Production deployment remains Phase 9 work.

**Decision** — Use Laravel 13, Inertia 3, Vue 3 with TypeScript, and Tailwind CSS 4 for the public site and customer entry journey. Use Filament 5 panels for customer operations and platform administration. PostgreSQL 18, Redis 8, Laravel Queue, Horizon 5, Scheduler, Pest 5, and Docker Compose support Phase 1. Laravel Storage supports private local use, and S3-compatible storage integration is planned for ingestion. PHP 8.4.1 is the locked compatibility floor for Pest's Symfony dependencies.

**Rationale** — Each interface can enforce its own audience and permissions while using the same domain actions. A coordinated compatibility check keeps PHP, Laravel, Filament, frontend tooling, and test tooling on a supported combination.

**Alternatives considered** — A shared Filament panel would put customer and platform capabilities behind one panel boundary. A standalone SPA would require a separate API contract and authentication surface for the initial web application.

## D004 · Exact money and immutable financial evidence

**Status** — Exact currency-aware arithmetic and original evidence preservation required. Representation and storage details proposed.

**Decision** — Represent normalized amounts as signed integer minor units with an explicit currency and a stable scale for the imported value. Preserve source files, source rows, mapping versions, and normalized values with traceable links. Carry exact decimal text through ingestion. Validate range and scale at the normalization boundary. Reject excess precision in the MVP and require an explicit policy for any future rounding or conversion.

**Rationale** — Stable normalization and exact arithmetic support comparisons and auditability across imports and runs. Stored evidence lets operators review original values when source interpretations are disputed.

**Alternatives considered** — Fixed-scale SQL decimals provide exact arithmetic and variable fractional precision when needed, with conversion and rounding policies across the database and PHP boundary. Raw source amounts alone cannot support stable comparisons across different source formats.

## D005 · Provider-independent imports and safe retries

**Status** — CSV and Excel support, duplicate protection, and idempotent jobs required. Accepted formats and identity rules proposed.

**Decision** — Start with CSV and `.xlsx` and persist import batches, mapping versions, and row outcomes. Separate exact file replay, source-record deduplication, and job retry identity. Preserve the source rows behind duplicate candidates. Keep durable workflow state in PostgreSQL and use Redis and Horizon for job delivery and operations. D011–D014 spell out the proposed Phase 2 boundaries.

**Rationale** — A repeated upload, a repeated job attempt, and distinct transactions with the same visible attributes have different failure modes. Separating them preserves valid transactions and makes retries predictable.

**Alternatives considered** — File hashes alone miss overlapping exports. Attribute-only row fingerprints can collapse legitimate repeated transactions. Synchronous imports keep execution within a request and make large files harder to support.

## D006 · Deterministic matching and atomic decisions

**Status** — Atomic allocations, auditable decisions, explainable runs, and explicit currency comparison required. MVP matching scope and persistence design proposed.

Phase 4.0 refines the open decisions in [D037](#d037--phase-40-reconciliation-architecture).

**Decision** — Start with deterministic full one-to-one exact matching of eligible same-currency records, using configured normalized reference equality and source direction conventions. Leave contested candidates for review. Require evidence, authorization, and a reason for manual financial decisions. Confirm and reverse matches transactionally with stable locking order, available-amount checks, and audit records. Preserve prior decisions when reversing. Retain the rule version and input and outcome evidence needed to reconstruct each run.

**Rationale** — Deterministic rules make confirmed results easier to inspect. Transactional allocation changes keep concurrent runs and manual operations from claiming the same amount. Historical evidence allows operators to explain outcomes after rules or available balances change.

**Alternatives considered** — Similarity scoring and automatic tie-breaking increase coverage while making ambiguous decisions harder to justify. Grouped and partial matching introduce search and allocation cases that can be delivered after the first workflow is validated.

## D007 · Billing owns plans and entitlements

**Status** — Separate entitlement logic and deferral of payment-provider integrations required. Commercial policies open.

**Decision** — Give Billing ownership of plan definitions, entitlements, and usage. Enforce applicable limits at application entry points and use idempotent usage recording. Introduce controls in Phase 8.

**Rationale** — Subscription and volume policies can change independently of financial invariants and run history.

**Alternatives considered** — Embedding quotas and plan names in matching or import logic makes commercial policy part of financial processing. Adding payment-provider billing during earlier phases expands the delivery scope.

## D008 · Membership roles and exactly one owner

**Status** — Adopted for Phase 1.

**Decision** — Use the Owner, Admin, Analyst, and Viewer role enum with an explicit permission mapping. PostgreSQL uses a unique generated key for owner memberships and a deferred foreign key from each organization to that key. The transfer action serializes organization mutations, promotes a verified member, and moves the previous owner to Admin in one transaction.

**Rationale** — One source for membership roles and a commit-time ownership constraint enforce the invariant even if a future write path bypasses the application action. An independent platform flag keeps operational access separate.

**Alternatives considered** — A partial unique index alone enforces at most one owner. A duplicate `owner_user_id` pointer would need a further constraint to stay consistent with membership roles.

## D009 · Shared authentication and invitation delivery

**Status** — Adopted for Phase 1.

**Decision** — Use one user model and Laravel web session across all surfaces. Platform grants require a trusted shell, a verified target, and recorded confirmation. Use expiring single-use invitation digests, verified email binding, and Redis delivery with tenant scope. Store invitation token material outside audit and queue payloads. Queue delivery can be retried for an undelivered invitation.

**Rationale** — Shared credentials keep email identity and session checks consistent. The invitation remains a database operation even when its notification is delayed or resent.

**Alternatives considered** — Separate panel guards duplicate identity flows. Public registration of platform administrators removes the trusted provisioning boundary. Synchronous invitation email couples organization operations to the mail transport.

**Recovery verification** — The browser exercised the shared registration and verification flow, onboarding, password recovery, and joining an invited organization through mail actually delivered by the Redis and Horizon worker. A stale invitation preview returns an HTTP conflict and leaves membership state unchanged. PostgreSQL commit-time tests verify the named ownership constraint.

## D010 · Local runtime and queue defaults

**Status** — Adopted for Phase 1.

**Decision** — Run the web application and CLI on the development host and use loopback-bound Compose services for PostgreSQL, Redis, and Mailpit. The queue defaults to Redis and defers dispatch until commit. Pest uses the separate `reconciliation_test` database and refuses cached or mismatched database configuration.

**Rationale** — The local services can be reproduced on Apple Silicon and x86 Linux. An application image and Linux deployment configuration can be added during the production phase.

**Alternatives considered** — A database queue would require its own job store and would leave Redis-backed Horizon without those jobs. A full application container adds local image and volume management alongside the existing native development workflow.

## D011 · Persistent sources and canonical upload evidence

**Status** — Proposed in Phase 2.0.

**Decision** — Model the source account separately from file transport. Scope one canonical upload batch to organization, source, and SHA-256, with one selected dataset and private object metadata held on the batch. Keep original bytes and immutable published rows. Archive source and template records without deleting their evidence.

**Rationale** — Source history survives rename, archive, or a future change in transport. Scoping exact-file identity distinguishes independent sources. A single upload object per batch avoids a separate file lifecycle while the product accepts one dataset from the file.

**Alternatives considered** — A separate file entity allows several batches per object but introduces independent reference and retention rules. A broader uniqueness scope would merge uploads with different source provenance. Independent identical imports and additional sheet selections from the same workbook and source remain outside the approved MVP.

## D012 · Durable revisions for queued ingestion

**Status** — Proposed in Phase 2.0.

**Decision** — Persist inspection, parsing, and validation operation identity and claim state on the batch, pin configuration per stage, and use fenced writes and bounded staged publication. Use a validation record for each mapping revision. Dispatch after commit and recover eligible pending work from PostgreSQL.

**Rationale** — Inspection, parsing, and validation have different inputs and safe restart boundaries. Persisted state survives duplicate delivery, missed enqueue, cancellations, and delayed workers. Validation history remains available without an independent generic attempt ledger.

**Alternatives considered** — A dedicated outbox or attempt ledger supports broader event and retry history at higher storage and operational cost. Redis-only coordination cannot establish the PostgreSQL evidence and confirmation invariants.

## D013 · Lossless and bounded file readers

**Status** — Implemented in Phase 2.3. Production workload sizing remains in Phase 2.6.

**Decision** — Use bounded native PHP CSV reading and evaluate a read-only XLSX adapter on the PHP 8.4.1+ baseline. Require exact stored numeric text, stable row and cell positions, inert formula metadata, and enforceable stream and archive limits. Start with UTF-8 CSV and one eligible `.xlsx` worksheet per batch.

**Rationale** — Exact numeric text preserves what the file supplied. A narrow parser contract supports bounded worker cost and verifiable provenance. An OpenSpout 4.33.0 fixture returned a rounded float for a stored decimal and normalized scientific notation. ZIP/XML extraction retained the original lexical representation.

**Alternatives considered** — The locked OpenSpout dependency reduces installation needs if a supported lexical-value path can be verified. A full spreadsheet library offers more format coverage, with additional dependency and resource evaluation needed. See [Parsing and inspection](INGESTION.md#parsing-and-inspection) for references and provisional limits.

## D014 · Immutable mapping and preparation boundary

**Status** — Implemented in Phase 2.4.

**Decision** — Store reusable mappings as source-specific immutable versions. Record the saved version or inline snapshot plus resolved settings in each validation revision. Begin with all-or-nothing preparation of the latest successfully validated revision, and pass immutable provenance and validated exact input to Phase 3.

**Rationale** — Templates and defaults can evolve while earlier interpretations remain reproducible. Confirmation is one auditable action with an unambiguous set of rows. Transaction normalization keeps its own currency, identity, correction, and posting rules.

**Alternatives considered** — Partial preparation can reduce rework after a small number of row errors, but requires explicit exclusion review, a frozen included set and retry rules. Duplicating mapped values for every row simplifies reading but adds sensitive copies and retention surface. Implemented Phase 3 evaluators must consume prepared evidence reproducibly.

## D015 · Approved Phase 2 MVP decisions

**Status** — Approved with the Phase 2.1 brief. Source decisions are implemented in 2.1. File and preparation decisions govern later assignments.

- Organization-owned sources identify an account or system independently of ingestion transport. A source can carry multiple currencies. The default currency is optional and applies only when deliberately selected as a mapping default.
- Archival preserves source identity and historical evidence. The MVP excludes hard deletion. Phase 2.1 supports restoring an archived source with the same ID and name reservation.
- Identical uploads in the same organization and source resolve to one canonical batch. Failed imports retry that batch. Independent identical imports are outside the MVP. XLSX supports one selected worksheet per workbook and source.
- Prepared imports are immutable. The MVP prepares entire valid datasets and excludes partial preparation.
- Original file downloads require an organization Owner or Admin. Automatic financial evidence deletion is deferred pending a formal retention policy.
- Introduce configurable ingestion limits with defaults of 25 MiB and 100,000 records. Initial formats are UTF-8 CSV and XLSX.

**Phase 2.1 implementation choices** — Preserve the approved seven classifications and support optional account label, currency and IANA timezone. Currency validation checks three-letter syntax. Phase 3 owns the supported currency set. External identifier reliability will be modeled when a mapping can bind it to a specific field. Source management is delivered in the customer panel in 2.1 as required by the implementation brief.

## D016 · Verified storage before registration

**Status** — Implemented in Phase 2.2.

**Decision** — Write each candidate to a new private key and verify its size and SHA-256 before inserting the canonical batch. Coordinate writer and cleanup with an object-scoped PostgreSQL advisory lock. Compensate or sweep unreferenced candidates while preserving all registered evidence. A batch registration and its audit event commit together. Duplicate submissions reuse the canonical record and produce no separate audit event.

**Rationale** — One database transaction can protect identity, lifecycle and the reference without implying atomicity with filesystem or object storage writes. A durable due time enables scheduled integrity checking after broker failure. Revisions fence stale jobs. Permission and checksum are verified before streaming a download, with an audit event for the authorized transfer attempt.

**Alternatives considered** — Publishing a provisional batch before the write would require a separately visible staging lifecycle. A standalone file ledger would duplicate file identity for the initial one-batch-per-object design. Directly streaming unverified bytes could disclose data from a corrupt or replaced object. See [storage consistency and limitations](INGESTION.md#phase-22-storage-consistency).

## D017 · Revision-scoped parse publication and snapshot recovery

**Status** — Implemented in Phase 2.3.

**Decision** — Publish one immutable source-row revision per import. Stage rows in bounded transactions and gate every write on a PostgreSQL lease token. Atomically update provenance and status with the completion audit. Use two-minute dispatch reservations for Redis delivery and a 120-second database lease for a maximum 60-second job. Recovery rebuilds staging with the same parser version and profile. Verified private local snapshots eliminate the gap between hashing and consuming the source.

**Rationale** — One long parsing transaction would hold database resources while reading and decompressing. A short commit per chunk caps the write working set. PostgreSQL publication remains authoritative across worker death, broker redelivery and cancellation.

**Alternatives and deviations** — A heartbeat and checkpoint resume were considered. A fixed lease covers the short worker deadline, and a bounded deterministic replay avoids storing tokenizer or ZIP positions. Setup inspection is an authorized read-only action that exposes options and shape hints. The worker validates the confirmed profile against verified bytes. Persisted inspection jobs and customer previews add queue state and sensitive copies, and remain deferred with the customer workflow. Native spool files are short-lived and lock-protected. Post-termination cleanup requires the hourly sweep.

## D018 · Deterministic validation with bounded diagnostics

**Status** — Implemented in Phase 2.4.

**Decision** — Require exact positional structure for saved-version reuse and pin resolved settings and timezone transitions on submission. Block mapped formula and spreadsheet error cells in all fields. Detect repeated declared stable IDs inside a batch with a scoped PostgreSQL grouping pass. Persist source positions and safe diagnostic codes with exact summary counts and a pinned detail limit. Derive interpreted values from immutable evidence at the Phase 3 boundary.

**Rationale** — Source and mapping edits, timezone database changes, and worker environment differences cannot reinterpret completed validations. Keeping derived values out of the validation tables avoids extra sensitive copies. Stable IDs are evidence-quality assertions for a single file. Transaction deduplication remains a separate concern.

**Alternatives and limits** — An allowlisted strict format set avoids free-form date rules and locale inference. Local timestamp interpretation uses captured transitions across 1900–2199. Whole-day workbook serials are the supported Excel date mode. Validation reuses the batch's existing physical lease columns and deterministically restarts pending scans after a failed attempt. Exact totals survive the bounded diagnostic detail cap. Corrections to Prepared evidence require separate approval.

## D019 · Persisted customer ingestion and bounded previews

**Status** — Implemented in Phase 2.5.

**Decision** — Use a tenant-scoped batch detail page to resume work, with Filament action dialogs and a page for each validation result. The UI obtains processing state from PostgreSQL while the dashboard uses actual tenant metrics. The scheduler and Horizon continue to drive jobs. Confirmation submits the exact displayed validation ID.

**Rationale** — One transient wizard would lose the link between browser state and background work after navigation. A durable batch URL allows resumption, duplicate reuse, and historical review. Timed refresh is limited to the visible detail page during active work.

**Evidence access** — Apply the existing Owner/Admin original evidence permission to raw header/cell previews and bounded mapped samples. Analysts map by position and can use compatible versions. Known members with financial-record read access can inspect counts and value-free diagnostics. Browser temporary uploads are actor-scoped, non-serving and expiring. The original download endpoint keeps its existing authorization and audit.

**Limits** — Setup suggestions are read on demand. Raw previews show ten rows per server page and mapped samples evaluate five rows. Full validation remains the authority for readiness. Prepared correction requires a separate product decision.

## D020 · Protect ingestion evidence and scheduler recovery

**Decision.** Prevent direct deletion of a registered import batch in PostgreSQL, including before it has child evidence. Reject ambiguous workbook date metadata and scalar cells with child markup, and cap each parsed relationship list at the existing ZIP entry limit. Give the three durable dispatch sweeps a three-minute overlap mutex.

**Rationale.** Before source rows exist, a deleted batch row leaves a registered original eligible for orphan cleanup. Imported workbook structure needs a single financial interpretation and bounded in-memory metadata. An abandoned scheduler mutex previously lasted up to 24 hours, even though PostgreSQL dispatch reservations expire after two minutes.

**Consequences.** The retention trigger adds protection without rewriting records. XLSX hardening applies to upcoming parses and leaves historical snapshots and parser signatures intact. The new scheduler timeout is bounded and the existing PostgreSQL reservation and lease checks remain authoritative across overlapping sweeps. Future retention workflows require an explicit architectural decision. See the [Phase 2.6 findings](PHASE-2.6-REVIEW.md#findings-and-remediation).

## D021 · Resolve the historical evaluator explicitly

**Decision.** Retain financial evaluators by version. New validation requests pin the configured current implementation. Workers, retries and the Prepared reader resolve the exact stored version. An unavailable version fails with `validation_contract`. Keep the version 1 evaluator and its behavioral dependencies available for historical evidence.

**Rationale.** Published rows, mappings and effective settings retain the inputs required for replay. Persisting another collection of interpreted records during ingestion would duplicate sensitive evidence and introduce another retention surface.

**Consequences.** A semantics change requires a new evaluator version. A refactor can retain its number only after equivalence is established against golden and integration fixtures. This rule applies to exact decimal and date helpers, timezone and day-system interpretation, direction and identifier rules, repeated identifier selection and mapping input semantics. Retain older implementations for as long as evidence references them. Deploy a new implementation before making it current, and include all referenced versions in any rollback build. The Prepared reader checks the active tenant member's original-evidence permission and uses the pinned mapping, effective settings and passed validation without consulting current source defaults. See the [closure review](PHASE-2.6.1-REVIEW.md).

## D022 · Exact Money and versioned currency metadata

**Status** — Approved in Phase 3.0. Phase 3.1 implements Money and currency policy. Phase 3.2 adds exact canonical persistence.

**Decision** — Use 64-bit PHP signed minor units with a symmetric range that excludes `PHP_INT_MIN`. Check bounds before casting and performing arithmetic, and serialize minor units as strings. Accept surplus fractional zeros. The canonical record persists primary magnitude plus explicit source direction. Currency catalog edition 1 supports 17 verified fiat codes from the 2026-09-17 SIX snapshot. Reject earlier dates and unsupported codes. Commercial release requires historical coverage targeting 2000-01-01 where authoritative metadata permits. SYP remains excluded because the redenomination reused the same code and scale. A missing pinned edition fails explicitly. See [the implemented API and catalog provenance](TRANSACTIONS.md#3-exact-money-and-currency).

**Trade-off** — Bounded exact numeric would extend amount range with additional conversion and validation complexity. A repository catalog pins historical meaning across deploys. A current-only currency feed would make replay dependent on external changes.

## D023 · Source identity and immutable observations

**Status** — Phase 3.2 implements persistent source contracts and lineage. Phase 3.3 implements authorized registration, validated operator attestation and trusted-key resolution. D018 checks within-file repeats.

**Decision** — Require an immutable source contract and explicit attestation of the exact confirmed mapping for stable external identity. Enforce tenant/source key uniqueness. Fall back to distinct source row identity when there is no trusted key. Preserve one immutable outcome per published evidence row, using multiple observations to document overlapping exports.

**Trade-off** — A file hash protects exact-file retries. It misses changed exports with overlapping records. A heuristic based on amount, date or reference can collapse legitimately distinct transactions. Row identity preserves both and can leave possible repeat observations for review.

## D024 · Bounded checkpoints and audited batch visibility

**Status** — Phases 3.2 and 3.4 implement durable execution state, published query predicates and the audited execution lifecycle.

**Decision** — Pin one normalization execution to one exact Prepared batch. Admit same-source work in explicitly recorded order, checkpoint bounded pages under a revision and lease fence, and publish all outcomes in a single audited state transition. Use PostgreSQL due work and Redis delivery. Add a worker-only Prepared read for the active claim, preserving the existing member gate.

**Trade-off** — Immediate chunk visibility can leak incomplete financial results. A one-transaction bulk import increases lock and rollback cost. The execution visibility gate avoids both and may pause a source behind a failed predecessor. Abandonment requires an explicit policy.

## D025 · Conflict holds and the reconciliation boundary

**Status** — Phase 3.3 implements the approved published evidence and eligibility reasons. Matching and correction remain later checkpoints.

**Decision** — Preserve canonical financial facts on conflict. Keep partial enrichment on immutable observations. Exclude published conflicts, published trusted-key rejections, zeros and transactions using row identity from automatic reconciliation eligibility. Multiple reasons remain visible and later compatible evidence does not clear a hold. Corrections, supersession, reversal linking and full exception adjudication need separate approval.

**Trade-off** — Latest-observation wins would silently change historical financial inputs. Persisting a competing canonical record would conflate incompatible assertions under one trusted identity. A hold keeps both pieces of evidence and can defer reconciliation until authorized resolution is available. See [Transactions design](TRANSACTIONS.md).

## D026 · Exact creation lineage and publication boundary

**Status** — Implemented in Phase 3.2.

**Decision** — Keep the four approved tables and reuse the existing published batch, validation and source-row composite keys. Persist the stable mapping attestation actor and time against the immutable confirmed validation. A scoped deferred FK and reciprocal constraint triggers require the canonical record and its exact materialized origin to commit together. A processing execution is required for inserts and a published execution is frozen. Published FinancialTransaction reads and observation reads use separate execution predicates, and a linked observation also requires a published canonical origin.

**Rationale** — A scoped FK identifies the row. Reciprocal checks verify its outcome and exact creation relationship without copying raw evidence. A shared execution-row lock rejects appends after publication without granting worker claim authority. Complete publication cardinality, authorization and audit remain application responsibilities. See [implemented schema and boundaries](TRANSACTIONS.md#9-postgresql-records-and-constraints).

## D027 · Versioned comparison and fenced row persistence

**Status** — Implemented in Phase 3.3.

**Decision** — Bind rule version 1 to exact interpreted evidence, the pinned catalog and ordered accepted facts. Compare first accepted present values by source sequence and row position. Preserve currency and scale conflicts separately from like-unit magnitude differences. Keep business rejections distinct from contract and storage failures. Under verified execution authority, use scoped PostgreSQL conflict targets and recheck the winning row in a new statement. Canonical creation and a corresponding outcome join the caller's page transaction.

**Rationale** — Evidence ordering makes optional enrichment reproducible. Published projection queries isolate provisional evidence without duplicating canonical facts. Checking authority and immutable outcome content protects deterministic retries and source scope. Phase 3.4 supplies the authorized worker replay, cursor progress, lifecycle and publication audit. See [the implemented normalization boundary](TRANSACTIONS.md#14-implemented-phase-33-normalization).

## D028 · Wall-clock fences and recovery of normalization claims

**Status** — Implemented in Phase 3.4.

**Decision** — Give every acquired claim a PostgreSQL wall-clock deadline, an opaque UUID and the cursor at acquisition. Require the exact persisted cursor and live token for Prepared replay and checkpoint writes. Recheck the lease at commit for financial checkpoints, exhaustion and publication. Keep delivery reservations independent from claims and recover expired reservations and claims through a bounded due-work sweep.

**Rationale** — A replacement worker needs the execution lock, so a stale writer can finish a statement while preventing a replacement from fencing it. The deferred check rejects a commit after expiry, including when a stale worker still owns the locks. Persisting the starting cursor lets recovery distinguish a lost claim that already checkpointed from one that consumed the retry budget. The additive migration leaves the four existing tables and prior evidence intact.

**Trade-off** — A failed source head retains its sequence and suppresses later work. Retrying the same execution is possible once infrastructure or historical code is restored. Permanently inconsistent evidence requires operational escalation and separate product authorization for any remediation beyond a retry. The scheduler uses the default Horizon queue and durable PostgreSQL reservations, with no scheduler mutex required for correctness.

## D029 · Customer read projections and explicit normalization admission

**Decision.** Integrate immutable source registration and explicit normalization with the existing Filament Data Source and Prepared Import pages. Reuse the admission, attestation and retry actions. Build member-authorized catalog, status and evidence projections inside Transactions. Derive customer status from committed counts and durable execution state, and disclose final outcome counts after publication.

**Rationale.** Prepared evidence, financial facts and normalization execution have separate ownership and visibility boundaries. Narrow projections keep trusted identifiers, free-text descriptions, claim details and unpublished outcomes out of unauthorized responses. Bounded cursor pages and scoped existence predicates preserve distinct canonical rows across overlapping imports. Exact decimal display uses persisted units and scale.

**Consequences.** Customer history can expose safe progress while the worker is active. Only approved roles can inspect individual published issues. Existing Ingestion routes retain evidence authorization. A failed earlier run can block later work on its source. Formal operational remediation and workload verification remain separate gates.

## D030 · Versioned empty-row selection and single publication

**Decision.** Pin parser profile v2 for new parsing requests and retain v1 for already-pinned work. Apply the empty-row policy after decoding the full source record and enforcing physical limits. Preserve explicit empties and whitespace as evidence. Store bounded scan provenance with the published metadata. Keep the existing layout signature family for identical positional structures across both profiles.

**Rationale.** Worksheet style entries and delimiter-only records can represent empty source positions. Their presence does not establish a financial record. Raw evidence and exact accepted positions still determine historical replay and downstream cardinality.

**Consequences.** The immutable publication, validation foreign keys and Prepared pins remain authoritative. A general reprocessing workflow for an already-published import requires an explicit design for revision ownership and historical access. Corrected bytes use normal canonical upload registration on the same source. Manual regression of previously registered identical bytes uses a disposable QA source. See [ING-002 verification and status](PHASE-3.5.1-STATUS.md).

## D031 · Immutable parsing publications under the canonical import

**Status.** Approved for Phase 3.5.2.1 persistence, backfill, first publication, and historical reads.

**Decision.** Identify a parsing publication by organization, data source, batch and parsing revision. Bind every publication to the immutable original and preserve its row IDs and physical positions. Validations pin that durable publication. Source-row retention checks the publication registry. The batch keeps a frozen current pointer and verified compatibility mirrors. Prepared and Transactions retain their existing restrictive references and freeze.

**Rationale.** The current pointer controls active evidence. Validation, source rows and replay require historical identities that survive a later, separately authorized pointer advance. Keeping publication ownership with Ingestion preserves the existing queue lease, mapping and confirmation boundaries.

**Consequences.** This checkpoint permits only first publication. A later checkpoint may implement audited, fenced promotion after approving execution details. The initial product scope is a verified Owner or Admin with ImportFinancialRecords, an active source at admission, and an Awaiting Mapping import or explicitly supported Failed case with a publication. Ready, Cancelled, Parsing, Validating, Prepared and normalized imports are excluded. The initial transition is v1 to v2 with the same worksheet, header and delimiter, fresh validation, audit-based failed-attempt provenance and indefinite historical publication retention pending an approved retention policy. Authorized work may finish after source archival or membership revocation. The cutover requires compatible workers and a write fence. See [deployment and rollback](PHASE-3.5.2.1-STATUS.md#deployment-and-rollback).

## D032 · Fenced parser v1 to v2 reprocessing

**Status.** Approved for Phase 3.5.2.2 backend execution.

**Decision.** Store one retained request on the canonical batch. Keep the current publication mirrors on the base until the pinned target parse succeeds. Admit v1 Awaiting Mapping imports and Failed imports whose exact current validation failed with the limit or infrastructure category. Require an active source and verified Owner or Admin for admission, explicit retry, and return to mapping. Cancellation of admitted work remains available to those roles on an archived source. Already admitted workers use organization context and the exact durable work claim.

**Rationale.** Batch locks and existing work revisions serialize the change without creating a replacement import or a second lifecycle aggregate. PostgreSQL verifies the legal transition and expiry at transaction commit. The application remains responsible for operator authorization, source status, request confirmation, and worker token ownership.

**Consequences.** Keep new admission disabled until compatible Horizon workers are deployed and identified. A failure or cancellation preserves the base publication and the pinned retry request. A successful promotion retains prior publications, requires fresh validation, and leaves normalization opt-in. The customer workflow and inherited release gates remain separate. See [Phase 3.5.2.2](PHASE-3.5.2.2-STATUS.md).

## D033 · Customer confirmation and publication history

**Status.** Approved for Phase 3.5.2.3 customer integration.

**Decision.** Add confirmed reprocessing and recovery actions to the existing import detail. Use a server-generated request UUID and locked Livewire revision snapshot. Reuse the backend policy and application actions. Keep published and pending evidence distinct in the progress panel and expose exact publication and validation history through their established evidence permissions.

**Consequences.** Keep admission disabled by default and verify compatible workers before local activation. Publication history adds a bounded scoped read. The Phase 3.6 performance and inherited release gates remain open. See [Phase 3.5.2.3](PHASE-3.5.2.3-STATUS.md).

## D034 · Persist independent normalization rows in one fenced checkpoint

The 32-row probe attributed most client SQL time to repeated locks and claim/evidence reads inside the already fenced page transaction. Verify the claim, source mode and exact next published row prefix once under the page lock. Prefetch the scoped trusted identities and bulk insert canonicals and outcomes when candidate keys are independent within the page. A repeated candidate key follows row order through the existing comparison and append logic so the later row sees earlier accepted facts. A collision, exception or expired commit fence rolls back the full checkpoint. Keep the existing foreign keys, PostgreSQL triggers and final audited publication. See [measured write cost](PHASE-3.6-BENCHMARKS.md).

## D035 · Capture both published source cutoffs for input reads

Transactions supplies a member-authorized internal `PublishedInputs` contract. Capture the maximum published sequence of each selected source in a single PostgreSQL snapshot. Apply both the creation cutoff and the source-specific observation cutoff to historical projections. Check current published holds separately when evaluating a captured transaction's present eligibility. Run authority, persistence and decision-time locking require Phase 4 approval. See [the input boundary](PHASE-4-INTEGRATION-BOUNDARY.md).

## D036 · Run normalization recovery every ten seconds

Use Laravel's sub-minute background scheduler for the existing normalization dispatcher. A 15-second sweep leaves zero nominal headroom after the 120-second lease, two scheduler alignment waits and the 30-second backoff. Ten seconds leaves ten seconds for ordinary scheduling, broker and claim overhead in that timing model. Keep the 100-head cap and PostgreSQL arbitration. Apply the existing local database deadlines to the initial due scan so a blocked scan fails and later sweeps can run. Keep the claim, reservation, failure budget and publication contracts. See the [recovery and operations evidence](PHASE-3.6.1-RECOVERY.md).

## D037 · Phase 4.0 reconciliation architecture

**Status** — Phase 4.0 is approved for the Phase 4.1 configuration foundation. Changes to Transactions interfaces and implementation of runs, matching and allocation require separate approval.

**Decision for review** — Use bounded exact one-to-one matching of published eligible records with reciprocal uniqueness, a pinned input and allocation revision, and organization-and-purpose full-consumption claims. Stage all candidate decisions before authoritative application. Keep each decision, claims and audit atomic, and publish the completed run report separately. Coordinate live eligibility with existing source-publication locks. Preserve historical matches and expose later published holds for review.

**Rationale** — One payment can document an order collection and separately appear in a bank settlement. Purpose ownership permits that relationship while preventing duplicate consumption for either purpose. Bounded reciprocal search avoids resolving contested evidence by traversal order. Short decision transactions preserve the source publication boundary and allow safe resumption.

See the [design decision register](RECONCILIATION-DESIGN-DECISIONS.md) for alternatives, approvals, scope deferrals and risks.

## D038 · Version the exact-reference configuration

Phase 4.1 implements two closed purposes, oriented scope with the same-pair constraint, and typed immutable reference-only policy. Allow current role-compatible source classifications and an explicit role declaration for Other. Configuration creation requires attestation of independent sources. Require publication before archival so that reactivation can validate the existing policy. Keep current display names separate from immutable identity, orientation and policy provenance.

Provision a zero-revision purpose lazily inside draft creation. Lock the organization, current actor, ordered sources when needed and the configuration before publishing. Pair uniqueness and the scoped pointer remain PostgreSQL constraints. Publish and activate together with audit, and preserve the prior version. Defer allocation revision advancement and amount/date-only fallback. See [Phase 4.1](PHASE-4.1-STATUS.md) and [later approvals](RECONCILIATION-DESIGN-DECISIONS.md#approval-boundaries).

## D039 · Pin admission and checkpoint the published input prefix

Phase 4.2 is approved for run admission and input loading. Acquire organization, current actor, ordered source, purpose and configuration locks before capturing both publication cutoffs and the purpose revision. A member can replay the same UUID and intent after archival under current admission authority. Independent duplicate submissions arbitrate through PostgreSQL uniqueness and create one audit. Historical loading uses only the exact persisted initiator membership and frozen boundary.

Use the existing bounded Transactions projection and seal input loading through exact per-side checkpoints. Keep the revision-zero production availability adapter until Phase 4.4 supplies claim intervals. A nonzero revision without that adapter fails explicitly. Keep Search, Apply and the worker lifecycle under separate approvals. See [Phase 4.2](PHASE-4.2-STATUS.md).

## D040 · Stage reciprocal exact-reference findings after sealed search

Select the admitted canonical page before joining accepted evidence to eliminate the observed import-row-first plan shape. Keep the existing projection edition because its scope, values, evidence winners and keyset order stay equivalent. Use indexed historical reference membership to count all relevant competing canonicals, including excluded and reporting-boundary records. Cap distinct degree at eight with a ninth sentinel and abstain if a separate evidence budget prevents complete proof. Seal both searches before evaluating an exact reciprocal pair. Keep one finding per captured endpoint and one signed delta per unresolved pair. The Apply gate owns live revalidation and any financial write. [Phase 4.3 design and verification](PHASE-4.3-STATUS.md)

## D041 · Apply exact proposals with a purpose clock and bounded report publication

Use the approved organization, actor, ascending-source, purpose and run lock order. Under the source locks check current published eligibility and the exact required reference. Under the purpose lock check live active claims. Each accepted match advances the purpose once and opens both full claims at that revision. One left-finding disposition supplies both participants' financial outcomes while retaining staged proof. Use a deferred database guard for the match, bilateral claims, purpose sequence, audit and exact durable checkpoint. Compute report totals from bounded classified finding pages, publishing the final summary and completion audit atomically. Reject schema rollback after financial progression. [Phase 4.4 record](PHASE-4.4-STATUS.md)

## D042 · Lease reconciliation progress to a verified execution member

Keep one operational execution row per admitted run. Dispatch uses a scoped reservation and a worker exchanges it for an exact revision and claim token. Each bounded page reauthorizes the persisted executor and commits its checkpoint and financial writes together. A deferred PostgreSQL guard rejects an expired claim even when the holder still has the locks. A retry or Owner/Admin adoption requires an audit and increments the execution revision. Keep admitted pins, prior actors and committed decisions immutable. Use the existing shared Horizon queue and a ten-second bounded sweep. Recovery measurements retain the missed 180-second stress target during simultaneous worker loss. [Phase 4.5 recovery](PHASE-4.5-RECOVERY.md)

## D043 · Present committed reconciliation through the customer panel

Use the customer panel's verified member context for every action and direct record read. Keep admission and financial mutations behind their existing application actions. Read progress from a narrow committed status projection and open the sealed report, findings and matches on separately scoped routes. Link participants to existing Transactions lineage and import evidence access. Cursor pagination bounds history and findings. The match detail reads current evidence for the two exact participants and preserves the historical decision. [Customer workflow](PHASE-4.6-CUSTOMER-WORKFLOW.md)

## D044 · Guide import mapping with the source’s registered identity

Resolve mapping guidance from the import’s scoped data source. Members who can configure mappings can see the registered identifier meaning. Full identity assurances remain available to Owner and Admin. The registration form converts explicit permanence, uniqueness and non-reuse confirmations into the existing assurance record. Keep the External ID and its uniqueness assertion optional for ingestion. Stable identity normalization still requires both fields and the existing attestation. [Phase 4.6.1 verification](PHASE-4.6.1-STATUS.md)

## D045 · Assess downstream readiness before freezing an import

Read the exact validation and approved source identity to present independent validation, normalization and automatic reconciliation prerequisites. An unmapped reference is a preparation warning. A validation with blocking errors remains ineligible for preparation. The review shows a bounded authorized sample evaluated by the exact historical evaluator with its pinned settings. Preserve the immutable Prepared mapping, original evidence and existing normalization admission. Historical mapping correction and controlled evidence enrichment require a separate architecture review.

## D046 · Present financial relationships from sealed and scoped evidence

Combine the published report buckets for display only within the same currency and stored scale. Aggregate amounts as exact minor-unit integers and keep discrepancies separate from source totals. Preserve one findings row per admitted source record. A comparison uses a persisted reciprocal pair, and a previous decision link uses a claim at the run’s pinned purpose revision. Current evidence checks run for the bounded list page or a single match. They leave the original decision and claims intact. [Phase 4.6.2 verification](PHASE-4.6.2-STATUS.md)

## D047 · Install the reviewed structural finding INSERT guard

Replace the immediate finding guard through a reversible migration using the reviewed PostgreSQL definitions. A zero- or one-sample INSERT can establish the same proof through one scoped lookup that retains the run row lock. Misses continue through the original ordered checks. The measured improvement requires no trigger replacement or data rewrite and preserves validation for attempted conflict-suppressed inserts. Use the existing engine and worker contract across the migration and its rollback. [Phase 4.7.2A integration](PHASE-4.7.2A-STATUS.md#approved-finding-guard-integration)

## D048 · Replan the audit witness at financial COMMIT

Install the exact reviewed audit witness from `2d22a59` through a reversible function replacement. Planning the audit read per match prevents a cached small-table actor scan from persisting as audit history grows. The extra planning has a measured cost when refreshed statistics already favor the exact index. Keep the same deferred trigger and validate the original actor, target, type and metadata along with the exact claims, purpose revision and finding checkpoint proofs. [Investigation](PHASE-4.7.2B-APPLY-INVESTIGATION.md#phase-472b2-deferred-audit-witness) · [Integration](PHASE-4.7.2B-STATUS.md#phase-472b3-deferred-audit-witness-integration)

## D049 · Phase 5.0 exception management and manual reconciliation

**Proposed for architectural review.** Phase 4 development closure is approved at `979eb5a`. No Phase 5 implementation or commercial acceptance follows from that approval. Decide each item before authorizing Phase 5.1. The [workflow](EXCEPTIONS.md), [financial contracts](PHASE-5-ARCHITECTURE.md) and [checkpoint plan](PHASE-5-ROADMAP.md) depend on these choices.

| Decision                      | Recommendation                                                                                                                                                                                                                        | Rationale and cost                                                                                                                                                                             |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 5A · Case intake              | Start review on demand from a published finding or committed match. Reuse a permanent record, pair or match case within its configuration. Attach evidence explicitly and reopen with a reason.                                       | Preserves ownership across repeats without a job or per-run fan-out. Unopened work remains in Findings. Related but different subjects may require separate disposition.                       |
| 5B · Administrative authority | Use existing investigation permission for cases, notes, proposals and rejection. Only a separate Reconciliation command changes claims.                                                                                               | Reviewers can explain a shortfall or dispute without erasing it or creating an accounting adjustment.                                                                                          |
| 5C · Approval authority       | Use existing confirmation permission for Owner, Admin and Analyst and reversal permission for Owner and Admin. Require investigation and financial view for both. Allow self-confirmation and self-reversal within those grants.      | Small teams can complete the workflow. Independent verification is absent. Decide explicitly whether any evidence path or reversal needs a second actor before adopting this policy.           |
| 5D · Manual evidence          | Accept only corroborated missing references or fully displayed exact candidate choices under [manual policy v1](EXCEPTIONS.md#manual-policy-v1). Require the same published run, current active version and unchanged source cutoffs. | Preserves exact units, identity, eligibility and scope. Human corroboration has limits. Fresh imports, hidden contenders or intervening claims may require a new run or leave work unresolved. |
| 5E · Financial persistence    | Share the existing match, full-claim and purpose model. Distinguish manual origin, permit proven reference absence and give a reversal its own revision.                                                                              | One allocation ceiling across writers. Requires origin-specific database proofs, history readers and a compatible rollout. A separate manual ledger would risk double allocation.              |
| 5F · Reversal                 | Permit one bilateral release of a committed automatic or manual decision, even if later disputed or archived. Require a fresh risk review. No automatic exclusion or replacement.                                                     | Corrects an association without editing evidence or clearing holds. Later eligible Apply can match the records again. A lasting veto would change engine policy.                               |

## Open questions by phase

| Resolve by                          | Question                                                                                                                                     | Why it matters                                                                                                                                                                              |
| ----------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Phase 9                             | Which PostgreSQL deployment roles own migrations, application traffic, and operational work? Do deployment needs justify row-level security? | Local Compose uses an isolated development owner. Production needs explicit database grants and retention controls.                                                                         |
| Phase 2                             | Which source, replay, correction, raw evidence access, retention and input policies should be approved?                                      | Resolve at the checkpoints in [Phase 2 status](PHASE-2-STATUS.md#outstanding-product-decisions).                                                                                            |
| Phase 3.6 and operational readiness | Define formal remediation for an unrecoverable source head.                                                                                  | Determines recovery and whether a blocked source needs a later explicitly authorized release path.                                                                                          |
| Commercial release                  | Establish authoritative historical currency coverage targeting 2000-01-01 where available.                                                   | Earlier dated evidence remains unsupported in edition 1.                                                                                                                                    |
| Phase 5                             | Confirm financial correction authority.                                                                                                      | Phase 3.5 approves customer read disclosure. Correction and adjudication authority remain open. See [Phase 3 approval gates](TRANSACTIONS.md#13-approval-decisions-and-retained-deferrals). |
| Phase 5                             | Approve [D049](#d049--phase-50-exception-management-and-manual-reconciliation), including self-confirmation and reversal authority.          | Source correction and supersession remain separate decisions.                                                                                                                               |
| Phases 6–9                          | Which fields can operational staff view, and is time-bound support access to tenant data ever required?                                      | Affects privacy boundaries, audit obligations, and incident handling.                                                                                                                       |
| Phase 8                             | What counts toward a usage limit, when do periods reset, and how do plan changes affect queued work?                                         | Determines quota enforcement and retry-safe metering.                                                                                                                                       |
| Phase 9                             | What workload envelope, availability objectives, recovery targets, and release evidence are required?                                        | Determines load testing, retention sizing, and deployment readiness.                                                                                                                        |
