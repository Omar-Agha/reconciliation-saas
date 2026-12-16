# Architecture

The application is a modular Laravel monolith with one codebase for web requests, queue workers, and the scheduler. Phase 1 implements Identity and Access, Tenancy, and a foundational Audit module. Phase 2 implements Data Sources and Ingestion, including historical replay of Prepared evidence under member authorization.

Transactions owns exact Money, canonical financial facts and their observations. Its [published input boundary](PHASE-4-INTEGRATION-BOUNDARY.md) captures two source publication cutoffs in one database statement. Reconciliation uses pinned evidence for staging and coordinates current eligibility and reference checks with source publication before authoritative decisions. [Reconciliation design](RECONCILIATION.md)

## Technology stack

| Layer                       | Planned technology and responsibility                                                                                                                                                  |
| --------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Application                 | Laravel and PHP for request handling, authentication, authorization, business workflows, and persistence.                                                                              |
| Public application          | Inertia.js, Vue 3, TypeScript, and Tailwind CSS for marketing, authentication, registration, and organization onboarding.                                                              |
| Operational interfaces      | Separate Filament panels for customer operations and platform administration.                                                                                                          |
| Data and work execution     | PostgreSQL for authoritative records, Redis for queues and cache, Laravel Queue for asynchronous work, Horizon for Redis queue supervision, and Laravel Scheduler for recurring tasks. |
| Files                       | Laravel Storage with a private local disk for development and private S3-compatible object storage for production.                                                                     |
| Verification and deployment | Pest for automated tests and Docker for reproducible deployment.                                                                                                                       |

Phase 1 uses Laravel 13, Filament 5, Inertia 3, Vue 3, Vite 8, Tailwind 4, PostgreSQL 18, Redis 8, Horizon 5, and Pest 5. The dependency lockfiles capture versions and the PHP compatibility floor is 8.4.1. Predis supplies the Redis client on hosts without the PHP Redis extension. See [local setup](../README.md) for runtime requirements.

## Application interfaces

| Surface        | Responsibilities                                                                                                                                                                   | Authorization boundary                                                                                                                                                                                     |
| -------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Public website | Landing page, product details, use cases, pricing, legal pages, registration, sign-in, and organization onboarding.                                                                | Public content is anonymous. Authenticated onboarding actions apply validation and account authorization.                                                                                                  |
| Customer panel | Organization settings, team management, data sources, imports, transactions, reconciliation rules and runs, match and exception review, reports, audit history, and subscriptions. | An active membership establishes the organization. Policies check the member’s role and the requested operation within that organization.                                                                  |
| Platform panel | Organization and account administration, plan and subscription administration, platform usage, failed job monitoring, operational health, and platform audit records.              | Explicit platform permissions govern entry and operations. Platform roles grant access only to authorized platform metadata and actions. Tenant financial records remain governed by tenant authorization. |

Controllers, Filament resources and actions, Livewire components, and Vue pages handle presentation, request validation, and response mapping. They call the application actions and permission checks used by other entry points. Route middleware, panel access checks, and server-side collection queries apply at their respective boundaries.

## Phase 1 identity and organization workflows

All surfaces share the `web` guard and `App\Models\User`. Public Inertia pages handle login, registration, signed email verification, password reset, and account settings. The customer and platform panels require a verified account and apply panel-specific authorization on requests and Livewire updates. Session payloads are encrypted in PostgreSQL. Credential changes rotate session state and Laravel's authenticated-session middleware invalidates sessions using an older password hash.

The customer Filament panel uses an organization-specific URL. Tenant switching selects a URL and authorizes its membership on the server. Users with no memberships reach the public organization creation flow. Organization settings, team management, invitations, and ownership transfer use actions in Tenancy. These mutations lock the organization and recheck the actor's current role under the lock.

`organization_memberships` is unique per organization and user. A unique generated key admits one owner row per organization. A deferrable reverse foreign key requires that row at commit. Organization creation and owner transfer are transactions and record audit events within the same commit. The old owner becomes an Admin on transfer. Owner assignment is restricted to that workflow. Admins can assign Admin, Analyst, and Viewer roles.

Invitations expire in seven days. The acceptance action checks the intended email against a currently verified account and consumes the invitation in the same commit as membership and audit creation. The acceptance link uses a URL fragment. The Inertia client transfers the token in a POST body and the server protects it in the session until review. The queued delivery carries organization and invitation identifiers. PostgreSQL records the token digest and nonce used for delivery.

Platform authority comes from an explicit user flag set by `platform:grant-admin` for an existing verified account. `/admin` provides read-only organization, membership, and user views. `/admin/horizon` requires the same platform authority. Platform roles and queue context grant no tenant membership permissions.

| PostgreSQL records                           | Relationships and constraints                                                                                                                                    |
| -------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `users`, `password_reset_tokens`, `sessions` | Accounts have unique normalized emails. Laravel tracks password resets by email and encrypted sessions by opaque session ID.                                     |
| `organizations`, `organization_memberships`  | Membership links an account and organization. The role and generated owner key enforce valid membership states and exactly one committed owner.                  |
| `organization_invitations`                   | Invitations reference their organization, inviter and, after acceptance, the accepting account. There is at most one open invitation per organization and email. |
| `audit_events`                               | Histories link a user or an explicit system actor to a target identifier and, where applicable, an organization. Application actions append entries.             |
| `failed_jobs`, `migrations`                  | Laravel records failed jobs and tracks applied migration versions. Redis holds the active queue and Horizon metrics.                                             |

## Module ownership

| Module              | Owns                                                                                                                                                                  | Main collaborations                                                                                                                                          |
| ------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Identity and Access | User accounts, authentication, account lifecycle, and platform permissions.                                                                                           | Supplies authenticated identities to Tenancy and explicit platform permissions to administrative entry points.                                               |
| Tenancy             | Organizations, invitations, membership lifecycle, tenant roles, and organization context.                                                                             | Associates Identity and Access users with organizations and supplies tenant authorization to customer operations.                                            |
| Data Sources        | Organization-owned source definitions and source configuration.                                                                                                       | Supplies scoped source metadata to Ingestion and Reconciliation.                                                                                             |
| Ingestion           | Private source files, import batches, column mappings and templates, raw records, validation outcomes, and preparation.                                               | Uses scoped Data Sources metadata and exposes prepared input to Transactions beginning in Phase 3.                                                           |
| Transactions        | Money and currency policy, transaction identity, canonical financial facts, observation outcomes and normalization executions.                                        | Consumes exact Prepared Ingestion evidence, preserves row provenance and exposes bounded published inputs and eligibility.                                   |
| Reconciliation      | Owns financial purposes, configurations, immutable versions, run checkpoints, staged findings, authoritative decisions, full claims and immutable report publication. | Uses Data Sources, Tenancy, Audit and the published Transactions contract. Later matching supplies authorized results to Exceptions and Reporting.           |
| Exceptions          | Review items, classifications, investigation notes, and resolution workflow.                                                                                          | Reads reconciliation outcomes and calls authorized Reconciliation actions for financial decisions.                                                           |
| Reporting           | Tenant-scoped report generation, export formatting, and report access.                                                                                                | Reads authorized transaction, reconciliation, and exception results.                                                                                         |
| Audit               | Tenant and platform audit entry storage and query access.                                                                                                             | Accepts actor, operation, scope, and evidence references from the action recording a decision.                                                               |
| Billing             | Plan definitions, subscription state, usage accounting, and entitlements.                                                                                             | Uses organization identifiers and usage events. Entry points apply plan checks before starting work, while financial invariants apply independently of plan. |

Reconciliation uses normalized transactions and explicit rules as inputs. Matching strategies live inside Reconciliation, with a clear distinction between candidate selection and committing allocations. Source formats, file parsing, Filament, and billing provider integrations stay outside the engine. A module that needs another module’s records uses a named query or action that preserves scope and ownership. Read paths can use scoped joins where useful and reviewable.

## Repository layout

The following paths describe implemented and future ownership. `app/Modules/` currently contains `IdentityAccess`, `Tenancy`, `Audit`, `DataSources`, `Ingestion`, `Transactions`, and `Reconciliation`.

| Path                                                                          | Contents                                                                                                                   |
| ----------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| `app/Modules/<Module>/`                                                       | Business code organized by ownership, including actions, models, value objects, policies, jobs, and events where needed.   |
| `app/Models/User.php`                                                         | Shared Laravel identity model used by the public web guard and both Filament panels.                                       |
| `app/Http/`, `routes/`, `resources/js/`                                       | HTTP entry points and middleware, route definitions, and the public Inertia frontend.                                      |
| `app/Filament/Customer/`, `app/Filament/Platform/`, `app/Providers/Filament/` | Panel resources, pages, and providers with explicit registration boundaries.                                               |
| `database/migrations/`, `database/factories/`, `database/seeders/`            | Versioned schema and synthetic development fixtures using Laravel conventions.                                             |
| `tests/Feature/`, `tests/Unit/`                                               | Tests grouped by module or entry point. Production database constraints and concurrency behavior are tested on PostgreSQL. |

Use focused, typed actions for workflows and value objects for domain concepts with validation or arithmetic. Use backed PHP enums for stable states and protect state transitions in the owning module. Use Eloquent where it fits. Encapsulate repeated queries or business rules when doing so preserves a meaningful boundary. Use database transactions and constraints where consistency depends on multiple records or concurrent execution.

## Phase 2 ingestion boundary

Phase 2.0 proposes a Data Sources module for persistent source identity and defaults and an Ingestion module for private file evidence, exact-file identity, parsing, versioned mappings, and preparation. An import batch owns its evidence and workflow state. A source-specific template owns its immutable versions. Completed validation and preparation preserve their exact provenance. Phase 3 owns exact monetary conversion, financial transaction identity, and materialization.

Filament delegates to tenant-scoped application actions using the existing memberships and permission enum. Uploads and downloads use private Laravel storage. Redis/Horizon carries identifier-only jobs with explicit worker tenant context. PostgreSQL retains the lifecycle, bounded processing checkpoints, and fenced claims used to recover after missed dispatch or worker failure. See the [ingestion design](INGESTION.md) and [implementation checkpoints](PHASE-2-STATUS.md).

Phase 2.1 registers `DataSourceResource` at `/app/{tenant}/data-sources`. `CustomerAccess` establishes tenant context around the resource's policy checks, queries, and actions, including on Livewire requests. `DataSourceQuery` scopes list and detail queries. `ManageDataSources` checks membership and role again under the organization lock and locks the current row for updates, archive, or restore. Audit events commit in the same transaction. The schema provides `(organization_id, id)` as the future ingestion foreign-key target.

Phase 2.2 uses a dedicated non-serving Laravel disk for original bytes and PostgreSQL for canonical batch identity. Registration follows verified storage completion. Writers and orphan cleanup coordinate through a per-object advisory lock. Upload and retry serialize with source archival. Owners, Admins, and Analysts can upload and manage batches, while Viewers can read scoped metadata. Original evidence download requires the distinct Owner/Admin permission and returns a verified private stream. The scheduler queues due integrity checks through Redis/Horizon. Recovery is fenced by revision. See [storage consistency and failure windows](INGESTION.md#phase-22-storage-consistency).

Phase 2.3 freezes a tenant-authorized parser profile and retrieves a byte-count and SHA-256 verified private snapshot. Format adapters in `Ingestion/Parsing` emit positional source records. PostgreSQL stages them in bounded revision-scoped chunks. Short batch locks validate worker tokens before each write. Publication commits metadata, the visible revision, the Awaiting Mapping state and audit as one database operation. Tenant-qualified keys and triggers protect published rows and provenance. Redis/Horizon transports IDs only. The scheduler recovers missed dispatch or expired leases, and the private spool has its own lock-aware cleanup. See the [extraction and resource contract](INGESTION.md#parsing-and-inspection).

Phase 2.4 adds source-specific immutable mapping versions and an inline alternative. An import validation pins the published parse, effective interpretation, diagnostic limit and validator version. The worker shares the existing batch revision and lease across parsing and validation. Source rows are read in bounded chunks, and only safe diagnostic codes are staged. PostgreSQL publishes the result and audit together, with a second explicit atomic transition to Prepared. The tenant-scoped read API exposes validation summaries and safe diagnostics. The [mapping and validation contract](INGESTION.md#mapping-and-validation) defines the Phase 3 evidence boundary.

Phase 2.5 connects the application operations to customer Filament resources. The batch detail route derives stages and available actions from the committed batch. Livewire action arguments carry only the inputs needed by the backend, including the displayed revision on confirmation. The resource pages re-establish tenant scope for each action and query. Private temporary uploads, bounded raw previews, and safe diagnostic reads are separate access paths. The original delivery boundary and PostgreSQL state transitions remain shared with other entry points.

Phase 2.6 protects registered batch evidence before parsing creates dependent rows and bounds recovery scheduling with expiring mutexes. Phase 2.6.1 adds an internal Prepared cursor, with existing tenant and original-evidence permissions. It resolves the exact passed validation's retained evaluator and pinned settings against published source rows. The stored original verification provides provenance and the original-download path can reverify the bytes independently. See the [integration review](PHASE-2.6-REVIEW.md), [capacity measurements](PHASE-2.6-BENCHMARKS.md) and [closure review](PHASE-2.6.1-REVIEW.md).

## Phase 3 transaction boundary

Phase 3.0 proposes a Transactions module inside the monolith. Ingestion retains its immutable originals, published cells, exact confirmation and historical evaluator. The proposed normalization worker reads one claimed execution through the shared Prepared traversal, with separate scoped authority from the member original-evidence path. PostgreSQL owns durable request order, work fences and checkpoints, identity and publication. Redis and Horizon deliver work. Each bounded page commits its outcomes and cursor. A single audited execution transition exposes the completed batch. Reconciliation consumes published tenant-scoped records and eligibility through a named read interface. See [Transactions design](TRANSACTIONS.md) and [Phase 3 status](PHASE-3-STATUS.md) for the proposal and approval gates.

## Phase 4 reconciliation boundary

Transactions supplies the source-publication guard and bounded current eligibility and reference checks. Reconciliation owns the run, purpose revision, full claims and audit transaction. Apply locks the source pair in ascending order before checking current eligibility, reference and active claims. Transactions stays independent of Reconciliation persistence. Phase 4.5 covers background execution and recovery under the admitted authority. See the [concurrency protocol](RECONCILIATION.md#9-commit-time-concurrency-protocol) and [approval decisions](RECONCILIATION-DESIGN-DECISIONS.md).

The customer preparation review and import page read the same scoped assessment of financial validation, normalization prerequisites and automatic reconciliation limitations. Prepared imports remain immutable. The customer results pages read sealed per-unit report buckets, persisted findings and authoritative matches. Current participant evidence is a bounded Transactions read and appears alongside historical acceptance. [Phase 4.6.2 decisions](DECISIONS.md#d045--assess-downstream-readiness-before-freezing-an-import)

## Proposed Phase 5 boundary

Exceptions owns tenant review cases and their history. Reconciliation validates manual proposals and alone opens or closes claims in the existing purpose. Both modules use one PostgreSQL transaction for a command that links a case to a financial change. Transactions and Ingestion remain the authorities for source evidence. The customer panel calls scoped queries and actions. See the [workflow](EXCEPTIONS.md) and [persistence and locking proposal](PHASE-5-ARCHITECTURE.md).

## Tenancy and access

- Use a shared PostgreSQL database with a required `organization_id` on tenant-owned records. Accounts may belong to multiple organizations. Membership is unique within each user and organization pair, and tenant roles are attached to the membership.
- On each tenant request, resolve the organization through the authenticated user’s active membership. Scope collections, route bindings, record lookups, writes, and export queries to that organization. An identifier supplied by a caller must pass the same tenant lookup and policy checks as a list action.
- Enforce required organization ownership with foreign keys. For relationships between tenant-owned records, use composite foreign keys such as `(organization_id, data_source_id)` to the corresponding tenant and record pair. Put business identity uniqueness in the appropriate tenant or source scope, and index common scoped access paths.
- Keep tenant and platform authorization explicit. Scope caches and storage object keys by tenant. Authenticate and authorize downloads and export access before serving a file or issuing a short-lived URL.
- Test boundary cases for a user in multiple organizations, different roles across memberships, cross-tenant record references, collection queries, direct lookups, writes, jobs, and downloads as each surface is implemented. Test platform panel permissions independently of tenant membership.

## Background processing

Jobs carry an explicit organization identifier, resource identifiers, and a durable operation key where retries can repeat work. A worker establishes tenant context for each job, resolves records in that organization, and clears context on exit. On missing or inconsistent scope, the worker fails before processing financial records. Record the initiating actor or automation identity where relevant and apply the authorization policy for the requested operation.

PostgreSQL owns durable workflow state and idempotency guarantees. Redis queue delivery can repeat. Persist job inputs before dispatch and dispatch after the originating transaction commits. When adding an asynchronous workflow, provide a recovery path for pending work if dispatch fails after the commit. Use database uniqueness, transactions, and locking for operations that can be retried or run concurrently, and keep locks scoped to the records involved. Horizon access requires explicit operations permissions. Keep queue payloads and failure details suitable for that audience.

`TenantContext` is registered as a scoped service and clears its state in `finally`. Member context requires a verified account and a valid membership. The invitation job establishes trusted organization context without user permissions and looks up the invitation within that organization. Redis is the default queue connection and dispatches jobs after commit. An undelivered invitation can be requeued by resubmitting its address and role. A process failure after SMTP acceptance and before recording delivery can cause a repeat notification. The single-use acceptance guard still applies.

Phase 4.5 uses the shared Horizon `default` queue. The scheduler recovers already-admitted reconciliation runs through an indexed scan every ten seconds. PostgreSQL reserves dispatch before Redis sees an identifier-only job, tracks a single leased worker per run, and checks its revision and lease again at page commit. A worker establishes context for the persisted verified member. Owner/Admin adoption is explicit and audited. Customer scheduling policies require separate approval. [Reconciliation recovery guide](PHASE-4.5-RECOVERY.md)

## Data protection and audit

Use private storage for original files and generated reports. Generate storage keys on the server. Validate type and size at upload and enforce parser limits on file structure, expanded archive size, and resource use. Treat spreadsheet content as data and escape spreadsheet formula triggers in exports. Define file retention and deletion policies before production use.

Keep credentials in deployment secrets or approved encrypted storage. Keep raw source rows, file contents, and sensitive financial details out of queue payloads and ordinary logs. Record operational metadata using scoped identifiers, error categories, and correlation IDs. Rate-limit abuse-prone endpoints such as sign-in, registration, invitation acceptance, and uploads where applicable.

Append audit entries with the actor or automation identity, tenant or platform scope, operation, timestamps, and evidence references. Write financial decision audit records in the same transaction as the committed decision. Audit platform privilege changes and privileged actions through the separate platform access boundary.

## Localization

English is the initial interface language. Keep business messages and labels in translation resources as interfaces are introduced. Keep stored statuses, currency codes, monetary values, and timestamps independent of display locale. Use locale-aware formatting at presentation boundaries. Prepare layouts for Arabic by using logical spacing and alignment, direction-aware navigation, and appropriate handling of mixed-direction text and financial identifiers.

See [Domain](DOMAIN.md) for monetary and reconciliation invariants, [Decisions](DECISIONS.md) for rationale and open choices, and [Roadmap](ROADMAP.md) for phase boundaries.
