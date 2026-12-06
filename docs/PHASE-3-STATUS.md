# Phase 3 status

## Baseline and authorization

Phase 2, including Phase 2.6.1, is architecturally accepted for development as stated in the Phase 3.0 brief. The starting HEAD was `27c20df` on `main`, with historical evaluator resolution and Prepared replay in `655a980`. The [Phase 2.6.1 verification record](PHASE-2.6.1-REVIEW.md) and [Phase 2 status](PHASE-2-STATUS.md#261--architectural-closure-and-historical-replay) record 155 passing PostgreSQL tests and 1,274 assertions. Those results are inherited baseline evidence.

Phase 3.0 was approved at `99f031c`, Phase 3.1 at `d66b8ed` and Phase 3.2 at `406d51e`. Phase 3.3 inherits 261 passing PostgreSQL tests and 1,984 assertions. Local edits in `AGENTS.md`, `app/Providers/HorizonServiceProvider.php`, and `bootstrap/providers.php` were captured for byte comparison.

## Phase 3.6 audit

The customer approved the Phase 3.5.2.3 checkpoint `01d5e7f` to begin the final audit. Two live no-progress crashes required approximately 218 seconds to obtain replacement claims on the minute scheduler. [Phase 3.6 status](PHASE-3.6-STATUS.md)

## Phase 3.6.1 recovery and closure review

The customer approved the Phase 3.6 evidence at `9e546e1` and authorized the recovery scheduling follow-up. At the ten-second cadence, the maximum observed replacement claim was 170.127 seconds with continuous scheduler operation. The result includes a second no-progress retry and unchanged 30-second backoff. The full and 128 MiB bounded PostgreSQL regressions each passed 362 tests and 2,973 assertions. Phase 3 is recommended for architectural closure for development, subject to approval. Commercial release gates and the Phase 4 design decisions remain open. [Recovery record](PHASE-3.6.1-RECOVERY.md) · [Verification status](PHASE-3.6.1-STATUS.md)

## Phase 3.5.1 ingestion and customer UX

Authorized at `d31c6fd`. The [Phase 3.5.1 record](PHASE-3.5.1-STATUS.md) covers versioned empty-row handling, current blocking diagnostics, source-preview markers, corrected upload and identity guidance. A second parsing publication on an existing import requires architecture review. Phase 3.6 awaits separate approval.

## Phase 3.5 implementation and verification

Phase 3.5 was authorized at `734a7acf` for the customer Filament workflow. The [Phase 3.5 record](PHASE-3.5-STATUS.md) tracks source identity registration, Prepared admission, status and retry, and publication-scoped transaction and evidence inspection. Phase 3.6 awaits separate architectural approval.

## Phase 3.4 implementation and verification

Phase 3.3 was architecturally approved at `bc07eb5`. Phase 3.4 supplies the explicit Prepared admission and retry actions, safe member progress, worker-only Prepared replay, bounded page commits and audited publication. PostgreSQL owns source order, claims, retry budgets and dispatch reservations. Redis and Horizon deliver revision-qualified jobs. The [Phase 3.4 record](PHASE-3.4-STATUS.md) tracks independent verification, measurements and remaining gates. Phase 3.5 authorization is recorded above.

## Phase 3.3 implementation and verification

| Unit | Implementation | Verification |
| --- | --- | --- |
| Baseline and boundaries | Reviewed | Verified `406d51e`, the existing Prepared and evaluator contracts, tenant lock order, immutable lineage, scope indexes and exact outcome code constraints. |
| Versioned row rules and comparison | Implemented | Initial focused suite passed 18 tests and 84 assertions for pure conversion, version resolution, fault classification and financial comparison. |
| Source registration and attestation | Implemented and verified | PostgreSQL proved Owner/Admin authority, revoked and foreign access denial, pinned mapping assurance, registration audit rollback and one result under independent writer contention. |
| Fenced outcome writer and history | Implemented and verified | PostgreSQL proved source-head ordering, stale and foreign claim rejection, replay, overlap ordering, deferred origin and enclosing page rollback. A separate connection exercised the exact stable-key index race. |
| Published eligibility and evidence | Implemented and verified | The overlap oracle verified 11 canonical transactions and materializations, 4 observations, 2 conflicts, 2 rejections, 4 held and 4 eligible. Additional fixtures verify later visibility, multiple reasons and accepted-history provenance. |
| Scenario, regression and handoff | Verified for architectural review | Focused pure tests passed 18 tests with 84 assertions. Focused PostgreSQL passed 15 tests with 142 assertions, including independent locks, serialization SQLSTATE and available identity/history/hold indexes. Full PostgreSQL regression passed 294 tests with 2,210 assertions. Larastan, isolated-candidate Pint and documentation checks passed. |

Phase 3.3 adds internal source registration and attestation actions, versioned rule and row writer components, scoped accepted-history queries and published evidence DTOs. Verification uses eligible synthetic executions and authorized historic evaluator replay. Phase 3.4 supplies the production execution lifecycle in the section above. See the [implemented behavior and overlap oracle](TRANSACTIONS.md#14-implemented-phase-33-normalization).

Pest used the guarded `reconciliation_test` database with a process-local 512 MiB PHP limit. No production PHP setting, migration, historical evaluator or currency catalog changed. Frontend checks were outside scope because no frontend files or shared frontend contracts changed. The unrelated developer diff matches the starting bytes. The development database was outside the test configuration.

## Phase 3.1 implementation and verification

| Unit | Implementation | Verification |
| --- | --- | --- |
| Baseline and boundaries | Reviewed | Verified HEAD `99f031c`. Read the architecture, module conventions and historical Prepared evaluator contract. |
| Currency metadata and resolver | Implemented | Compared all 17 repository currency periods directly with SIX List One, published 2026-09-17. Verified the raw XML checksum. Confirmed the shared SYP code and redenomination against official sources. Tests passed for edition pinning, support floor, exclusions, unavailable editions, historical periods and scale changes. |
| Exact Money and serialization | Implemented | Tests passed for exact conversion, excess zeros, overflow in both directions, cross-currency and cross-scale rejection, zero, decimal formatting, and JSON boundary roundtrips. |
| Prepared temporal compatibility | Implemented | Golden replay and PostgreSQL Prepared tests passed for exact strings, separate direction, civil dates, historic offset seconds and UTC rollover. Tests repeated representative golden cases under two host timezones. |
| Regression and delivery | Verified for architectural review | Focused Pest passed 96 tests and 506 assertions, including existing Prepared replay cases. Full PostgreSQL Pest passed 247 tests and 1,724 assertions against `reconciliation_test`. Larastan and Pint on an isolated candidate passed. Frontend checks were skipped because no frontend files or shared frontend contracts changed. |

Phase 3.1 adds the value, catalog and error types under `app/Modules/Transactions/Money`, the `PreparedCivilDate` helper, focused tests in `tests/Unit/Transactions` and one PostgreSQL case in `tests/Feature/PreparedImportReplayTest.php`. The existing Ingestion evaluator and runtime paths retain their implementation. The development database was outside the test configuration. The existing unrelated developer diffs match their starting bytes.

Phase 3.1 is architecturally approved at `d66b8ed`. Edition 1 rejects evidence dated before 2026-09-17 and excludes SYP. Commercial release requires extending historical coverage toward 2000-01-01 where authoritative metadata permits. Supporting SYP requires reliable source-level denomination evidence and an approved unit identity.

## Phase 3.2 implementation and verification

| Unit | Implementation | Verification |
| --- | --- | --- |
| Baseline and constraint matrix | Reviewed | HEAD matches `d66b8ed`. Captured the unrelated developer diff. Verified existing source, published batch, validation and row key tuples in the ingestion migrations. |
| PostgreSQL schema and deferred origin | Implemented and verified | PostgreSQL 18.7 accepted fresh migrations and a logical copy with 10 Prepared batches and 600,047 import rows. The additive migration retained the evidence and ingestion constraint/trigger fingerprints and produced zero financial rows. An initial PL/pgSQL parse error was corrected before the successful retry. Constraints and origin tests passed 10 tests with 182 assertions. |
| Domain and published repository | Implemented and verified | Focused domain and Money tests passed 95 tests with 523 assertions. Verified exact persistence, civil date hydration and scoped publication through internal models and explicit read queries. |
| Regression and delivery | Verified for architectural review | Full PostgreSQL regression passed 261 tests and 1,984 assertions. Larastan, isolated-candidate Pint and documentation checks passed. Frontend checks were skipped because no frontend files or shared contracts changed. |

The initial full run exhausted the test process's 128 MiB PHP limit in the inherited CSV type probe. The interruption left trigger functions in `reconciliation_test` after Laravel's table-only refresh. Recreated only the guarded test schema and reran with a process-local 512 MiB limit. The original development database evidence fingerprints matched before and after the additive test. The three unrelated developer diffs matched byte-for-byte.

Phase 3.2 adds the migration `2026_12_04_000900_create_transaction_persistence.php`, the Transactions enums, internal models and published query, and PostgreSQL tests and fixtures. The origin tests use actual commits for valid and invalid cycles, and a second PostgreSQL connection demonstrates stable-key contention. Synthetic publications verify storage and query predicates. Phase 3.2 is approved at `406d51e`.

### Pre-implementation constraint matrix

All four tables are owned by Transactions. Generated bigint IDs are primary keys. Actor IDs are restrictive global user FKs. Scoped FKs are restrictive, including the deferred origin FK via deferrable `NO ACTION`. The field definitions and indexing rationale are in [Transactions schema](TRANSACTIONS.md#9-postgresql-records-and-constraints).

| Record | Fields and nullability | Keys and relationships | Structural guards and indexes |
| --- | --- | --- | --- |
| Source contract | Required source, mode, version and approval actor/time. Stable identity basis is conditional. | One per tenant/source. FK to the existing tenant/source pair. | Mode/basis shape and immutable rows. Unique source key supports lookup. |
| Execution | Required evidence pins, source sequence, versions, requester and progress. Stable attestation, scheduling, claims and terminal fields are conditional. | Unique tenant/batch and tenant/source/sequence. Source contract keyed by scope. Composite FKs to the published batch and validation parse tuple. | Prepared/current-Passed header guard. Pending initial shape, transition and monotonic progress checks. Freeze published records. Index runnable due work and unpublished source heads. |
| Canonical transaction | Required source, amount, currency/scale, civil date and exact origin. Trusted ID optional. Direction optional only for zero. | Scoped creation execution and deferred origin observation. Unique scoped trusted ID when present. | Immutable facts, finite civil dates and nonnegative bigint. Tenant/date and source/date keyset indexes. Publication follows creation execution. |
| Observation | Required published row and execution, outcome, issue array and recorded time. Transaction link and accepted or rejected payload are conditional. | Composite evidence chain, one outcome per row and one origin per transaction. Deferred trigger checks reciprocal origin. | Immutable facts, finite whole-second UTC instants with offset, bounded issue sets and optional text/components. Execution, transaction and rejected-key indexes. Publication requires its own execution and any linked canonical record to be visible. |

Application code retains member and worker authorization, actual attestation review, historical interpretation and currency lookup, equivalence decisions, claim ownership, real publication completeness, and audit atomicity.

## Phase 3.0 verification units

| Unit | Design status | Evidence and checks |
| --- | --- | --- |
| Repository and boundary review | Reviewed | Inspected the requested project documents, Git history, Prepared reader, evaluator, exact decimal and dates, mappings, tenant and audit entry points, scheduling and migrations. Verified the baseline and recorded the findings below. |
| Domain, financial identity and persistence | Drafted and reviewed for design | Checked exact-money examples and overlapping-fixture totals. Reviewed scoped FK targets against the evidence migrations, and recorded proposed outcome and origin constraints. |
| Execution, access and integration | Drafted and reviewed for design | Traced member and worker access, source lock ordering, scoped publication, stale work and audit behavior against the baseline. Recorded the Phase 4 read and eligibility recheck contract. |
| Roadmap and handoff | Approved at `99f031c` | Checked local links and anchors, table shape, all 17 invariants and all six proposed checkpoints. Compared the unrelated developer diff byte-for-byte. |

## Architectural findings

- The current Prepared reader is member-only and uses the original-evidence gate. The worker needs a narrower authority tied to an exact claimed execution. Organization context alone grants no evidence authority.
- The Phase 2 stable-ID toggle checks repeated values inside one file. It records no assurance regarding accounts, identifier lifetimes or overlap between files. Source identity policy needs an explicit Phase 3 boundary.
- Phase 2 interprets dates, exact decimal strings, currency syntax and source direction. Supported currency, currency scale and transaction range remain normalization decisions.
- Prepared evidence is already published and frozen. Normalization can reuse keyset paging and historical evaluator resolution and keep its due times, leases, audit and publication state separate.


## Proposed implementation checkpoints

Each checkpoint requires authorization. All implementation and implementation verification remain pending. The identifiers refer to the [financial invariant catalog](TRANSACTIONS.md#10-financial-invariant-catalog).

| Checkpoint | Scope and deliverables | Dependencies and invariants | Acceptance evidence | Exclusions |
| --- | --- | --- | --- | --- |
| **3.1 Money and currency foundation** | Typed exact Money, currency editions/resolver, exact conversion and checked arithmetic; representative financial fixtures. | Approve launch currency set, supported history, range and precision policy. I01–I05. | Golden conversion for USD/JPY/KWD, trailing zeros and rejection, historical lookup, 64-bit boundaries, guarded arithmetic and deterministic serialization. Contrast dates vs instants using Prepared fixtures. | Database schema, source policy, queues and workflow. |
| **3.2 Financial transaction domain and persistence** | Add source contract, execution, transaction and lineage schema together so scoped FK and origin guarantees are testable. Implement core transaction values, provenance shapes, legal states and scoped repositories. | 3.1, approved financial fields, source contract and PostgreSQL 18. I05–I10, I12, I14. | PostgreSQL tests of scoped keys and restrictive delete, immutable financial facts, execution shape, publication predicates and origin/observation integrity. Test fixtures and migrations preserve historical evidence. | Public action entry points, normalized writes from live imports, scheduling and UI. |
| **3.3 Identity, normalization rules and lineage** | Pure row interpretation from the replay result, source-policy registration and attestation, idempotent row outcome and overlap resolution under the same source lock. Produce bounded accepted-observation and issue projections. | 3.1–3.2; approved key assurance, comparison and holds. I01–I11, I13–I16. | PostgreSQL fixtures prove all identity scenarios, partial enrichment, conflict and rejection holds, raw evidence ownership and independent connections racing stable or row key constraints. Use supplied pinned evidence and synthetic claims. | Customer dispatch, historical re-normalization, correction resolution and matching. |
| **3.4 Prepared integration and execution** | Durable admission sequence, worker-scoped Prepared path, idempotent starts/retries, version compatibility, bounded page transactions, scheduler recovery, status gate and audit. | 3.2–3.3; approved ownership, membership revocation, source archive and fail-closed recovery. I06, I08–I09, I11–I17. | Full batch with accurate checkpoints and one publication audit. Live Redis/Horizon probes for delivery loss, stale claims, pre/post-commit kills, audit rollback and independent sources. Cross-tenant jobs and old versions fail closed as appropriate. | Filament screens, cancellation, abandon workflow and identity changes. |
| **3.5 Filament transaction workflow** | Explicit start and retry, status and progress, published transaction search and filters, safe lineage, issues, and existing evidence links. | 3.4 and approved role/field disclosure policy. I06, I08–I10, I14, I16. | Browser and Livewire role matrix and tenant tampering. Verify import filters include overlaps once, status is recoverable after reload, evidence stays restricted and no unpublished row leaks. | Dashboards, exports, reconciliation and exception resolution. |
| **3.6 Financial correctness, integration and performance audit** | Close the invariant matrix, verify the bounded Phase 4 read interface and snapshot cutoffs, rehearse old-version rollback and recovery, measure capacity on synthetic data. | 3.1–3.5; full isolated PostgreSQL/Redis/Horizon and browser environment. I01–I17. | Maintain the full baseline regression suite. Verify 99,999-row, high-byte, rejection-heavy, overlap and hot-key workloads, live worker faults and multi-worker contention. Record resource measurements, database plans and gaps. Approval required for any changed workload envelope or correctness trade-off. | Matching algorithms, production capacity claims, customer-data resets and reopening unrelated Phase 2 work. |

## Dependencies, approvals and risks

| Decision or dependency | Resolve before | Risk if unresolved |
| --- | --- | --- |
| Initial ISO set, historical windows, amount range and exact conversion compatibility | 3.1, verified | Customer evidence before the edition floor and evidence denominated in SYP require additional review. |
| Primary financial meaning, temporal semantics, optional money, identity and zero behavior | 3.3, implemented | First accepted facts and exact unit comparison determine compatible observations. |
| Source-wide uniqueness assurance, stable-mode operator attestation and legacy Prepared admission | 3.3 assurance implemented, 3.4 admission | Admission must bind the approved assertion to the exact Prepared evidence under current authority. |
| Holds for conflicts and trusted-key rejections, Phase 4 row-only eligibility, correction and reversal ownership | 3.3 exclusions implemented, Phase 4 and later workflows | Row-only use in automatic reconciliation, corrections and reversal linking require separate approval. |
| Explicit initiation, original evidence authorization, already-approved work after revocation or archive, failure/abandon policy | 3.4 | A failed source head can defer all later imports on that source until safe recovery. Worker authority must remain narrow. |
| Safe field disclosure and role-specific issue access | 3.5 | Normalized screens could leak raw evidence or leave operators without needed diagnostics. |
| Large batches, historical version inventory, restore and retention policy | 3.6 and production gate | Optional-value queries, index/WAL growth, replay and failed-source recovery may exceed development expectations. A deployment must retain every referenced implementation and catalog edition. |

The Phase 2 deferrals remain open. They cover production HTTP upload sizing, deep-page preview performance, S3-compatible verification, cleanup and operational visibility, XML resource-access instrumentation, and evidence retention and backup restoration. Complete the remaining XML verification **before production exposure to untrusted customer uploads**. The development acceptance supplied in the brief leaves that deployment gate in effect.

## Acceptance and verification plan

Phase 3.0 design acceptance requires an evidence-based baseline review, a coherent proposed design and concrete risks/decision gates, tenant-qualified persistence and sequencing, and a dependency-ordered plan with verification for each invariant. Design verification consists of reviewing the documents against the implemented reader, authorization, evidence migrations and Horizon patterns, checking examples and counts, checking links, and comparing the documentation-only Git scope and preserved developer diff.

Implementation acceptance requires each approved checkpoint above, all applicable [financial invariants](TRANSACTIONS.md#10-financial-invariant-catalog) and the [verification matrix](TRANSACTIONS.md#12-verification-and-development-benchmarks). Phase 3.1 verification is recorded separately above. Later execution and workflow checkpoints require live recovery on PostgreSQL and Redis/Horizon and customer workflow checks.

## Documentation and handoff

- [Transactions architecture](TRANSACTIONS.md) and this status record carry the proposed design, verification matrix and approval dependencies.
- [Architecture](ARCHITECTURE.md), [Domain](DOMAIN.md), [Roadmap](ROADMAP.md) and [Decisions](DECISIONS.md) record the Phase 3 boundary and visibly distinguish proposals from approved Phase 2 behavior.
- Phase 3.3 is ready for architectural review. Phase 3.4 requires its own authorization.
