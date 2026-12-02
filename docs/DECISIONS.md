# Architecture decisions

## Decision status

Requirements come from the project brief. Phase 0 architecture was approved for Phase 1 subject to the identity and tenancy decisions recorded below. Resolve each open question before the phase that depends on it.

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

**Decision** — Represent source amounts as signed integer minor units with an explicit currency and a stable scale for the imported value. Preserve source files, source rows, mapping versions, and normalized values with traceable links. Validate range and scale at the normalization boundary. Reject excess precision in the MVP and require an explicit policy for any future rounding or conversion.

**Rationale** — Stable normalization and exact arithmetic support comparisons and auditability across imports and runs. Stored evidence lets operators review original values when source interpretations are disputed.

**Alternatives considered** — Fixed-scale SQL decimals provide exact arithmetic and variable fractional precision when needed, with conversion and rounding policies across the database and PHP boundary. Raw source amounts alone cannot support stable comparisons across different source formats.

## D005 · Provider-independent imports and safe retries

**Status** — CSV and Excel support, duplicate protection, and idempotent jobs required. Accepted formats and identity rules proposed.

**Decision** — Start with CSV and `.xlsx` and persist import batches, mapping versions, and row outcomes. Separate exact file replay, source-record deduplication, and job retry identity. Design durable operation keys and uniqueness constraints around those different scopes. Quarantine or flag suspected duplicates when evidence is insufficient to identify a repeated transaction. Keep durable workflow state in PostgreSQL and use Redis and Horizon for job delivery and operations. Make committed work eligible for recovery when dispatch or processing is interrupted.

**Rationale** — A repeated upload, a repeated job attempt, and distinct transactions with the same visible attributes have different failure modes. Separating them preserves valid transactions and makes retries predictable.

**Alternatives considered** — File hashes alone miss overlapping exports. Attribute-only row fingerprints can collapse legitimate repeated transactions. Synchronous imports keep execution within a request and make large files harder to support.

## D006 · Deterministic matching and atomic decisions

**Status** — Atomic allocations, auditable decisions, explainable runs, and explicit currency comparison required. MVP matching scope and persistence design proposed.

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

## Open questions by phase

| Resolve by | Question | Why it matters |
| --- | --- | --- |
| Phase 9 | Which PostgreSQL deployment roles own migrations, application traffic, and operational work? Do deployment needs justify row-level security? | Local Compose uses an isolated development owner. Production needs explicit database grants and retention controls. |
| Phase 2 | Which source identifiers are stable, and how should overlapping statements, exact reuploads, and remapping a previously uploaded file behave? | Determines deduplication, correction, and safe retry semantics. |
| Phase 2 | Which file, row, retention, and access limits apply at launch? What customer deletion and evidence retention policies apply? | Affects parser selection, job sizing, private storage, and customer operations. |
| Phase 3 | Which currencies, scales, date formats, time zones, and sign conventions are supported initially? How are rejected values corrected while preserving original evidence? | Determines normalization, range validation, and exact comparison behavior. |
| Phase 4 | What run scope, reference normalization, input evidence, and overlap policy are needed to reproduce results? Can a run resume after committing individual decisions, or must the entire run commit as a unit? | Determines candidate boundaries, recovery and concurrency semantics, storage cost, and reproducibility. |
| Phase 5 | Who can confirm or reverse a manual match, and which actions require a second approver? | Determines permissions, state changes, and audit detail. |
| Phases 6–9 | Which fields can operational staff view, and is time-bound support access to tenant data ever required? | Affects privacy boundaries, audit obligations, and incident handling. |
| Phase 8 | What counts toward a usage limit, when do periods reset, and how do plan changes affect queued work? | Determines quota enforcement and retry-safe metering. |
| Phase 9 | What workload envelope, availability objectives, recovery targets, and release evidence are required? | Determines load testing, retention sizing, and deployment readiness. |
