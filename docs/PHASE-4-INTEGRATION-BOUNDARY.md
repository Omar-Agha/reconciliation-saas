# Phase 4 published input boundary

`PublishedInputs` is a Transactions-owned, internal, member-authorized query. It accepts a verified actor in the active tenant context and requires current `ViewFinancialRecords` permission on each call. There is no customer route for this contract. A persisted run and its background authorization require a Phase 4 decision.

| Operation | Contract |
| --- | --- |
| `capture($actor, $firstSource, $secondSource)` | Requires two distinct sources in the active organization. One PostgreSQL statement captures both maximum published source sequences. An existing source with no publication has cutoff zero. The resulting server-owned `PublishedInputBoundary` carries organization and both source cutoffs. |
| `page(...)` | Takes the capture, exact source, inclusive civil-date range, optional currency and exclusive `(date, transaction ID)` cursor. Requests 1–128 records and returns them in deterministic civil-date/ID order. Continue using the same boundary, source and filters. A later source publication changes neither the membership of this result nor any projected reference or hold. |
| `currentEligibility(...)` | Takes a captured source and transaction ID. Returns `null` for a transaction outside the input boundary, an empty list for an eligible transaction, and independent reasons otherwise. Hold lookup deliberately includes every currently published sequence. The statement observes the database snapshot in effect at the time of this call. |

Each DTO carries stable internal transaction and source identifiers, the civil date, exact `Money` with stored scale and creation-catalog verification, nullable explicit direction for zero, and the unambiguous accepted reference and its observation pointer. An ambiguous reference has an explicit ambiguity flag and no value. A single accepted UTC instant, when present, carries its observation pointer. The creation source sequence, normalization execution ID and origin observation ID provide the route to the exact original parser publication, source row, confirmed validation and evaluator, and normalization and catalog editions. Scoped evidence readers retain their separate authorization. The DTO omits original bytes, mapped cells, external keys, mapping configuration, descriptions and claim metadata.

The traversal exposes all records with their normalization-side reasons. An automatic consumer must exclude each record with a published conflict, trusted-key rejection, zero amount, or row-identity fallback. The `Money` type carries the exact amount, currency and stored scale. Compare only compatible units explicitly. The source pair remains independent even if dates, references or identifiers coincide.

## PostgreSQL verification

`PublishedInputsTest` opens a publication transaction on one connection and captures both sources on a second connection before the publisher commits. The old capture sees the earlier reference, keeps its original two-source scope across cursor pages, and excludes the new canonical. A fresh capture observes reference ambiguity and the subsequent canonical. The old capture's authoritative current check sees the newly published conflict and trusted-key rejection. Provisional financial evidence remains outside the capture. Additional cases cover empty sources, foreign source rejection, revocation, exact USD and JPY units, zero and row-identity reasons, and the authorized per-source cursor.

## Decisions for Phase 4

Architecture review must approve persisted capture provenance, run actor or worker authority, allowed archived-source selection, strategy-specific reference/direction/date semantics, and how the final decision transaction coordinates its current hold check with source publication and allocation locks. A current eligibility read is a statement snapshot. Commit-time decision authority will require an approved lock or equivalent serialization boundary so that a publication cannot race the decision. Publish no engine or matching behavior until the separate Phase 4 approval.
