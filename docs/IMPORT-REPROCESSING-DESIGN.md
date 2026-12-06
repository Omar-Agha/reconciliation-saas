# Reprocessing an unprepared import

## Decision requested

Approve a versioned Ingestion publication model for a canonical import. Keep one registered original per organization, data source and SHA-256. Append immutable successful parsing publications inside that import and let the existing batch identify which publication is current. Keep one active write operation per batch and retain the current Prepared and Transactions boundaries. This document proposes changes for review.

The approved Phase 3.5.2.1 persistence checkpoint is recorded in [D031](DECISIONS.md#d031--immutable-parsing-publications-under-the-canonical-import). The proposal below preserves the earlier design discussion. D031 controls initial admission scope, including the exclusion of Cancelled imports and the narrower Failed boundary.

The approved execution checkpoint and actual operation are documented in [D032](DECISIONS.md#d032--fenced-parser-v1-to-v2-reprocessing) and the [Phase 3.5.2.2 status](PHASE-3.5.2.2-STATUS.md).

[Phase 3.5.2.3](PHASE-3.5.2.3-STATUS.md) records the customer confirmation, progress, history and recovery integration.

## Baseline constraints

The import owns an immutable source, uploader, original bytes, byte count and hash. The current schema already partitions source rows by tenant, batch and work revision. However, the only published parsing revision is stored on the batch itself.

- `protect_published_import_structure` freezes the publication pointer, parser version, configuration and metadata after first publication. `protect_import_rows` protects the rows currently referenced by that pointer and stages only for the active parsing revision.
- `import_batches_workflow` excludes Parsing with a publication. `import_validations_evidence_fk` binds each validation to the batch's sole published revision. Diagnostics separately pin both the validation and the row at that parsing revision.
- Prepared confirmation requires the exact current successful validation and parse. The Prepared trigger freezes the whole batch. Transactions admission additionally requires Prepared and pins both the exact batch publication and validation with restrictive scoped foreign keys.
- After publication, the existing retry can return a Failed or Cancelled import to mapping or retry an eligible validation. Before any publication, it can retry parsing with the saved profile or explicitly return to setup. Identical bytes within the same source open the existing canonical import.

Changing the current pointer alone would orphan validation history and remove the current trigger's deletion protection from earlier source rows. Supporting history requires both protections to move to a stable publication identity first. See [the ingestion contract](INGESTION.md#postgresql-schema) and [incident evidence](PHASE-3.5.1.1-INVESTIGATION.md).

## Options

| Option | Benefits | Trade-offs | Recommendation |
| --- | --- | --- | --- |
| 1. Multiple immutable parsing publications under the existing import | Keeps source identity, original, canonical URL, row IDs and existing work-revision fencing. The batch points to one visible publication. Validation pins a durable historical key. | Adds a publication table, references and guarded promotion. Separates pending reprocess configuration from published metadata. Requires revision-aware readers and a carefully phased migration. | Smallest safe design for **an already-published, unprepared import**. |
| 2. Separate immutable processing attempts linked to the original | Gives each attempt a durable lifecycle identity, technical state and audit surface. Can retain a first-class record for every failed or cancelled attempt. | Requires an attempt aggregate, new work ownership, eligibility and locking rules, and broader read, queue, audit and migration changes. A successful attempt still needs an immutable publication and a current pointer. | Defer unless independent attempt history or a broader orchestration requirement is approved. |
| 3. Use current retry or setup reset where the architecture already supports it | Unpublished failures keep their original, source, canonical identity and pinned parser on ordinary retry. An explicit setup reset can return eligible unpublished work to parser selection. | Published rows, provenance and validation relationships stay frozen. It cannot change the active evidence set of a published import. | Use for the unpublished worker-version incident once a capable worker is available. Preserve normal retry for all other cases. |

Creating replacement imports for identical bytes on the same source would require changing the canonical identity constraint. A different source changes provenance and stable identity scope. Filtering previously published rows during validation would break the one-to-one relationship among the published row count, validation count and Prepared input. These paths do not meet the reprocessing requirements.

## Proposed persistence

1. **Immutable parsing publications.** Add `import_parse_publications` with a tenant, source, batch and parsing-revision key. Reference the canonical batch's scoped identity independently of its current pointer. Store parser version, exact profile, published metadata and authoritative row count, verified-evidence provenance, and known publication provenance. Bind every publication to the immutable batch original. Track new publication actor or worker and timestamp through the existing audit model. Backfilled timestamps or actors must be known from durable evidence. Preserve unknown provenance explicitly.
2. **Current pointer.** Retain `import_batches.published_revision` and add a same-scope foreign key into the publication table. Keep the existing composite batch key required by Transactions. Make reads obtain the publication data by the appropriate key. During migration, preserve the batch fields as verified mirrors of its current publication where legacy callers still need them. Protect publication rows against update and delete. Advance the pointer only on a same-batch successful publication with a greater revision. A prior publication remains addressable regardless of the current pointer.
3. **Validation references.** Repoint `import_validations_evidence_fk` to the immutable publication key after backfill and validation of the new foreign key. Keep validation IDs, sequence, request identities, effective settings, diagnostic foreign keys and scope constraints intact. Keep the current-validation stage guard bound to the exact current publication and current processing revision. Add the same-scope publication check in any write or replay that assumes current evidence. Preserve historical validation access by its own publication.
4. **Source-row retention.** Keep the existing row IDs, scoped uniqueness and original positions. Staging continues to use the current authorized work revision under its lease. Switch the row-protection trigger to guard every registered publication, including previous ones. Keep updates prohibited and block inserts or deletes in any published partition. Only an unpublished staged revision can be cleaned. Install the retention guard before enabling a pointer move.
5. **Pinned reprocessing request.** Retain the existing Parsing stage and store a reprocess request on the batch with its identity, exact base publication, target parser/profile and approved reason code. Allow Parsing with a current publication only while there is active work for that request and its same-batch base is current. Initial unpublished parsing retains its existing entry point. On failure or cancellation, clear active work and keep the last request as the durable basis for explicit retry. Retry verifies the same base and inputs and starts a fresh work revision. Clear the retryable request when a new publication succeeds or an authorized user explicitly resumes mapping on the previous publication. Preserve the request provenance in the audit history.
6. **Prepared and Transactions.** Keep the Prepared freeze and require the current confirmed validation and publication at admission. Existing normalization executions continue referencing the Prepared batch's unchanged composite key and exact validation. Reprocessing an import with Prepared or normalized evidence is denied at both the application and database boundaries. No new Transactions table or rewrite is required for this design.

Migration order is additive. Create publications, backfill from published tuples with bounded batches, compare counts and fingerprints, then add and validate new reference and retention constraints before switching readers or enabling promotion. Coordinate the deployment with existing writers. Either drain and restart them for the backfill and constraint cutover or explicitly maintain compatibility during backfill and prove that concurrent first publication produces both records atomically. Use a short verified write fence for the final reference switch if needed. Upgrade all readers and workers before enabling reprocessing admission. After any batch has a second publication, a rollback needs a compatible build that can read both publications and resolve every still-pinned parser version. Turning off new admission preserves the history already created.

## Authorization and lifecycle

### Admission

Initially expose **Reprocess with the updated parser** for active-source batches already published in Awaiting Mapping, Failed or Cancelled, with neither active validation nor active parsing and no confirmation. An earlier unsuccessful or absent current validation is eligible. Keep Ready, Parsing, Validating and Prepared out of the initial reprocessing entry point. An unpublished Failed batch uses ordinary Retry.

The proposed initial actor rule is a verified Owner or Admin with `ImportFinancialRecords` in the active organization. Keep ordinary retry permissions unchanged. Expanding reprocessing to other import roles is an approval decision. Require server-side source, stage and role checks even when the action is mounted in an earlier Livewire view. Follow existing organization, source, batch and work locks. Source archival before admission blocks it. Define explicit behavior for archival during authorized processing before enabling the action.

The confirmation shows the current publication, worksheet and header, target parser policy, and the requirement for fresh validation. It makes the affected import and retained original clear. Pin the new parser policy on the server from an approved compatibility path. The browser supplies the expected current batch and publication revision and explicit confirmation. The initial operation retains the same worksheet, header and delimiter where applicable. Audit the actor, base publication, target version, request identity and approved reason code. Keep raw workbook data, paths and operator free text outside queue messages and safe logs.

### Fencing and concurrent operations

In the admission transaction, check the expected current publication and workflow revision under lock, reserve a new monotonic work revision, set the pending parser inputs, and clear the **current** validation pointer while preserving its historical record. Serialize against mapping, validation, cancellation, confirmation and other reprocess requests. Duplicate submissions for the same base and request return the existing request, and competing requests require a refresh. Queue delivery continues to carry scoped identifiers and the work revision. Workers resolve and verify the saved profile, tenant, source, canonical batch and base publication.

Reuse the PostgreSQL claim token, due time, budget and work revision. Apply the lease and exact active revision checks to every stage write, stage cleanup, failure, and publication under the batch lock. Before promotion, recheck the token, live lease, expected previous publication, unchanged original and source policy. Delayed or duplicate workers must be unable to mutate published partitions, issue an audit for a different revision or misstate the batch as Failed. Use the existing committed reservation and bounded retry model. Automatic retries preserve the requested inputs for that revision.

### Visibility, publication and failure

| Condition | Customer-visible behavior and durable effect |
| --- | --- |
| Pending or active | Show reprocessing with the named previous publication still available for authorized inspection. The stage exposes no rows or provisional diagnostic totals. Validation, mapping mutation and preparation are unavailable during active reprocessing. |
| Successful parse | In one transaction check the staged row count and provenance, insert the immutable publication, advance the pointer, update the current metadata mirrors, clear the lease, enter Awaiting Mapping and record the completion audit. Keep historical rows and validations. Only the new current publication drives new preview and validation. |
| Failed or cancelled | Clear the claim and active work marker, retain the retryable request, previous publication and history, and remove only unpublished staging under the exact revision fence. Record the safe failure or cancellation. Offer authorized retry of the same pinned request or a deliberate return to the still-current previous publication for mapping. Returning creates a new workflow revision and requires fresh validation before preparation. |
| Historical navigation | Present the exact published revision attached to each validation. Keep original downloads and raw preview at the current evidence authorization boundary. Safe diagnostics describe their own historical revision. |
| Duplicate upload | Open the established import by the existing organization, source and SHA-256. Do not start a reprocess, change the registered original or change sources implicitly. |

Require newly selected or confirmed mapping and fresh validation on the active publication before preparation. Apply existing saved-template compatibility rules against the exact new positional layout. Even if v1 and v2 share a layout signature, pin a fresh validation record and resolve its effective settings again. If decoded width, header or layout differs, offer only compatible saved versions or a new explicit mapping. A historical Passed validation cannot authorize preparation of a newer publication. When inspecting an earlier validation, retrieve the historical publication metadata and exact source rows separately from the active pointer. Tests must cover replay and normalization pins across upgrade and rollback.

## Risks and planned verification

| Risk | Required verification before enabling |
| --- | --- |
| Orphaned historical evidence or cross-tenant join | Backfill exact counts and digests, validate scoped references, and attempt foreign publication selection, validation links, and historical row deletion after the pointer advances. |
| Partial promotion, old job completion or leaked staging | Use independent PostgreSQL sessions and real Redis workers. Test races with cancellation, validation, source archive and confirmation, lease expiry before promotion, duplicate requests, queue redelivery, audit rollback and process termination around commit. |
| Wrong financial population or rebinding | Check the exact A1:D6 behavior under versions 1 and 2, immutable legacy metadata, row cardinality, stable positions, mapping layout incompatibility, and that Prepared replay and normalization continue to use their originally pinned publication. |
| Evidence exposure or unbounded retention | Keep evidence permissions for both current and historical reads. Page by a revision-qualified cursor and test that raw cells, file paths and exceptions stay out of safe responses and broker payloads. Measure added storage, audit, data access and scan bounds. Historical retention or deletion remains a separate approved policy. |
| Mixed releases | Verify capable-worker readiness before switching the admission version. Exercise delivery to an older worker and a capable retry, and prove that disabling the feature and rolling back to a reader supporting the stored publications leaves every existing pin available. |

## Proposed checkpoints and decisions

1. **Operational recovery and error taxonomy.** Approve deployment sequencing, worker version evidence and a distinct safe parser-version failure category. Demonstrate ordinary retry of an unpublished mismatch. Review the [incident and failure guidance](PHASE-3.5.1.1-INVESTIGATION.md).
2. **Schema and historical readers.** Approve the publication identity, additive migration, retention trigger and read model. Backfill and verify exact historical counts, role boundaries and Prepared snapshots before permitting a second publication.
3. **Reprocess operation.** Approve eligible states and roles, active archive behavior, initial parser policies, retry/cancel behavior and explicit history navigation. Implement and verify locks, fencing and atomic promotion with no change to Prepared or normalized evidence.
4. **Customer acceptance.** Add the explicit confirmation and status flow, run the exact fixture and browser role matrix, compare old/new layouts and repeat deployment rollback and restoration drills. Review the [compatibility and fixture policy](INGESTION-COMPATIBILITY.md).

Open decisions are the initial reprocess role set, whether Ready imports should be eligible in a later increment, archive semantics after admission, the set of allowable parser transitions, any support for switching worksheet or header, how operators see history, and whether failed attempts need a first-class record beyond immutable audit events. Retention and migration lock budgets also require approval. Phase 3.6 and all inherited release gates remain separate.
