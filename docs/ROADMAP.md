# Implementation roadmap

Phase 0 architecture was approved for Phase 1. Use each phase's implementation brief to confirm its scope. Complete the end-to-end MVP workflow by Phase 7. Phase 8 adds commercial controls, and Phase 9 establishes production release readiness. See [Product](PRODUCT.md) for MVP boundaries and [Decisions](DECISIONS.md) for open design questions.

Each phase closes when its acceptance criteria are demonstrated through the relevant entry points and business-critical behavior is covered by automated tests. Changes to tenant ownership, permissions, financial state, or background processing require regression coverage for the relevant invariants. Test PostgreSQL-specific constraints and locking on PostgreSQL.

## Phase 1 — Project foundation, architecture, authentication, and tenancy

**Status — Complete and architecturally approved.** The verified application baseline is `5b81727`. Verification used PostgreSQL 18.7 and included 24 passing Pest tests, the frontend production build, formatting and static analysis, and Chrome workflows against both Filament panels and the running queue. See [the Phase 1 verification record](PHASE-1-STATUS.md).

- Record compatible stable dependency versions and local setup commands after architecture approval. The Laravel application boots with PostgreSQL and Redis and exposes an Inertia entry point and two dedicated Filament panels.
- A user can register, authenticate, create an organization, and select among organizations with active memberships. The database enforces valid and unique user–organization memberships. Tests demonstrate different roles for the same user in two organizations.
- Account verification, password recovery, account management, organization invitations, role changes, removal, and ownership transfer work through the shared identity and customer panel entry points. PostgreSQL enforces exactly one owner per organization at commit. Expired and consumed invitations cannot create memberships.
- Server-side checks reject an unauthorized tenant or panel selection through direct requests. A platform administrator can access authorized platform functions. Tenant financial authorization requires a separately verified tenant role.
- Queued invitation delivery establishes and clears organization context explicitly. Tests verify missing or invalid scope fails and subsequent jobs start cleanly. Horizon requires verified platform privileges.
- Critical organization changes and platform privilege grants record audit history in the same transaction. The phase closes after PostgreSQL migrations, the complete Pest suite, route and queue verification, a frontend build, static analysis, and available browser checks.

## Phase 2 — Data sources, file ingestion, and column mapping

**Status — Accepted for development through Phase 2.6.1.** The customer panel supports source management and the resumable ingestion workflow through immutable Prepared imports. The accepted baseline is `27c20df`, including exact historical evaluator replay in `655a980`. Production deferrals remain open, with remaining XML resource-access verification required before exposure to untrusted customer uploads. See [Ingestion design](INGESTION.md), [Phase 2 status](PHASE-2-STATUS.md) and the [closure review](PHASE-2.6.1-REVIEW.md).

- An authorized member can configure a data source, upload supported CSV and Excel (.xlsx) files, preview rows, and select or reuse a column mapping. Batch history shows processing status and errors with actionable row references.
- Upload validation rejects unsupported, malformed, or oversized inputs according to documented limits. The parser treats formulas as untrusted input and reports unsupported mapped cells with row references. Source files are stored privately and verified tenant authorization is required to retrieve them.
- Queued ingestion processes representative files within documented size limits with bounded memory. A retry or repeated submission within the approved identity scope cannot duplicate published source rows. An authorized confirmation binds the exact completed validation and prepares an immutable dataset with original file and row provenance for Phase 3.

## Phase 3 — Financial transaction domain and normalization

**Status — Architecturally approved and closed for continued development** at `9678344ed3f6bd96094d10ce5a2789074febee6c`. Commercial gates remain open. See [Transactions design](TRANSACTIONS.md), [Phase 3.6 audit](PHASE-3.6-REVIEW.md) and [Phase 3.6.1 recovery](PHASE-3.6.1-RECOVERY.md).

- Prepared input normalizes into exact monetary amounts with explicit currency, date and source identity, and a traceable link to the original row and confirmed validation. CSV and Excel fixtures cover multiple currency precisions, invalid precision, invalid dates, and range boundaries.
- Normalization outcome totals, overlapping observations, conflicts and rejections are visible to authorized users. Retrying normalization cannot duplicate outcomes or transactions, and independently valid rows with identical economic fields are handled using the approved source identity policy.
- Tenant-scoped transaction views show normalized values and authorized access to original evidence. Database and application tests reject cross-organization references and unauthorized reads.
- The 99,999-row Prepared envelope processes with bounded memory. Demonstrate PostgreSQL publication and audit atomicity, crash and broker-loss recovery, historical version compatibility and safe concurrent normalization, then verify the bounded eligibility read boundary for Phase 4.

## Phase 4 — Reconciliation domain and matching engine

**Phase 4 development closure is architecturally approved at `979eb5a`.** Phase 4.6 completed manual customer acceptance. Phase 4.7 qualified the approved engine, then rehearsed deployment, rollback, rolling workers and recovery on disposable services. The measured capacity, retained storage and shared-load latency gates remain open for commercial release. [Development closure report](PHASE-4.7.4-STATUS.md) · [Phase 4.7 checkpoints](PHASE-4.7-ROADMAP.md) · [Commercial acceptance register](PHASE-4-COMMERCIAL-GATES.md)

- An authorized member can configure supported matching conditions and execute a run over two selected data sources in the same organization. Each run preserves its input scope, rule configuration, and engine version or equivalent execution identity.
- The initial rule uses equality on the configured normalized reference and exact amounts in the same currency, with explicitly mapped transaction directions. The engine confirms only eligible, unambiguous one-to-one candidates. Tests cover ambiguous, unmatched, cross-currency, direction, and overlapping candidate cases. Results explain the applicable rule and outcome.
- Match and allocation changes commit atomically. PostgreSQL tests demonstrate that overlapping runs and queue retries cannot over-allocate a transaction or duplicate a committed financial outcome. Fixtures demonstrate reproducible results for the same inputs and rules.

## Phase 5 — Exception management and manual reconciliation

**Phase 5.0 is architecturally approved at `3a34015`.** The [exception workflow](EXCEPTIONS.md), [financial contracts](PHASE-5-ARCHITECTURE.md) and [approval decisions](DECISIONS.md#d049--phase-50-exception-management-and-manual-reconciliation) define the proposed MVP. See the [checkpoint plan](PHASE-5-ROADMAP.md) and [design handoff](PHASE-5.0-STATUS.md). [Phase 5.1 investigation](PHASE-5.1-STATUS.md) landed at `478ed1b`. [Phase 5.1.1](PHASE-5.1.1-STATUS.md) improves investigation usability within that financial boundary. Phase 5.2 requires separate authorization.

- Authorized reviewers can inspect source evidence, investigate unmatched and ambiguous records, record reasons and notes, and confirm or reject eligible proposals. They can create eligible full one-to-one manual matches and resolve or classify exceptions.
- An authorized reversal restores available amounts and retains the original match, its evidence, and a linked reversal record. Tests exercise decision and reversal permissions, atomicity, and conflicting operations.
- Manual financial actions record the actor, organization, time, reason, and affected records. Original source evidence remains available after resolution.

## Phase 6 — Customer dashboard, reporting, and audit workflows

- The customer panel supports navigation across imports, transactions, runs, matches, and exceptions with searchable and filterable tables, clear statuses, and meaningful empty states.
- Team management uses the invitation and membership workflows established in Phase 1.
- A reviewer can retrieve historical run reports and audit records through authorized views. Report totals reconcile to stored run results by currency. CSV exports neutralize formula-like text in untrusted fields. Tests verify tenant scoping for views and exports.

## Phase 7 — Public website and customer onboarding

- Follow up the [deferred Viewer walkthrough](PHASE-5.1.1-STATUS.md#deferred-work) in a dedicated checkpoint covering invitations, registration, verification, workspace navigation and organization switching.
- Public Vue pages present product capabilities, use cases, pricing information, and legal and informational content approved for launch. Registration, sign-in, and organization onboarding use the Phase 1 account and tenancy flows.
- An end-to-end scenario demonstrates a new customer reaching the customer panel, inviting a teammate, configuring data sources, importing two files, running reconciliation, resolving an exception, and exporting a report.
- The initial English flow is responsive and keyboard-accessible. User-facing strings and layout conventions support future localization and right-to-left layouts.

## Phase 8 — Subscription plans, usage tracking, and commercialization

- Billing defines plans and entitlements separately from the financial domain. The product enforces the approved limits at server-side application entry points and makes the active plan and usage visible to authorized users.
- Tests cover organization scoping, metering retries, quota boundaries, and concurrent requests. Platform operators can manage plans through authorized workflows with audit records.
- Payment-provider billing integration requires its own explicit approval and implementation brief.

## Phase 9 — Security hardening, performance, testing, and deployment

- The production Docker deployment operates with PostgreSQL, Redis, queue workers, Horizon, scheduled tasks, and private storage. Operators can monitor service health and failed jobs with authorization appropriate to each interface.
- Deployment and recovery exercises demonstrate database and storage restoration, safe job redelivery, and rollback or forward recovery using documented procedures.
- Release tests cover cross-tenant access through HTTP, Filament, jobs, files, and exports. The release review verifies upload protections, relevant rate limits, secure configuration, sensitive-data redaction, and auditable privileged actions.
- Representative large imports and overlapping reconciliation runs meet the workload and performance targets agreed before release. Critical financial and authorization regressions are resolved before deployment.
