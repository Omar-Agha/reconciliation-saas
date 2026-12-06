# Financial domain

## Confirmed requirements

- Every financial record and decision belongs to an organization. Reads and writes, including background processing, must establish the organization and enforce its boundary. Manual decisions require explicit tenant authorization and an audit record.
- Preserve original imported evidence and its provenance. Repairs, reclassification, and reversal must leave the original values and decision history available. Report invalid rows and retain enough information to explain how accepted rows were normalized.
- Store and calculate money with exact values and explicit currencies. Define precision and rounding. Cross-currency comparison requires a separately defined conversion rule and is deferred from the initial MVP.
- Prevent duplicate financial records from repeated imports, double allocation, and allocation above the available amount. Retrying work must preserve the business outcome. Concurrent runs and manual operations must keep financial state consistent. Confirmations and reversals must be atomic.
- Keep the engine independent of provider formats and interfaces. Deterministic matching evaluates explicit, prioritized strategies. Bound candidate searches, especially for groups. Ambiguity must reach review unless an explicit policy provides sufficient evidence to confirm a match.
- Preserve the rule configuration, inputs, and evidence needed to explain and reproduce execution results. Make automatic and manual outcomes distinguishable in history.
- The long-term scope includes one-to-one, one-to-many, many-to-one, partial, fee-adjusted, reference-based, and settlement-batch matching. It also includes amount and date tolerances, duplicate and missing transaction detection, overpayment detection, and refund and reversal relationships. A rule must expose any residual difference. Only genuine source records and explicitly modeled accounting facts can account for a difference.

## Terminology

| Term | Meaning |
| --- | --- |
| **Data source** | An organization’s configured origin of financial records, such as a payment provider statement or an order ledger. |
| **Import batch** | A traceable upload for one source that can be parsed, validated, and confirmed with a captured interpretation. Worker retries belong to this same batch. |
| **Source row** | Original row values and their location in the uploaded file, including the sheet or record position where applicable. |
| **Prepared input** | Published source rows and the exact mapping and validation revision the operator confirmed. This is the Ingestion handoff to Transactions. |
| **Normalized transaction** | A typed canonical financial record derived from source evidence, with a stable internal identity and creation provenance. |
| **Transaction observation** | Proposed Phase 3 record of one published source row's normalization outcome. New observations can add evidence for an existing transaction. |
| **Normalization version** | A pinned version of the Phase 3 conversion, identity and outcome rules, with a separately pinned currency catalog edition. |
| **Reconciliation configuration and version** | A customer configuration identifies an oriented source pair and financial purpose. An immutable version captures its typed matching conditions and ordered strategies. |
| **Reconciliation run** | A versioned execution against a captured scope of published transactions. Its inputs include excluded records needed to explain results. |
| **Matching candidate** | A transaction or bounded group that satisfies selection criteria for strategy evaluation. |
| **Matching proposal** | A staged relationship supported by the captured input and its ambiguity proof. |
| **Accepted match** | An authoritative financial reconciliation decision with exact participants and durable evidence. |
| **Allocation** | The exact consumed amount of one participant in an accepted match. Phase 4.0 proposes a full-consumption claim. |
| **Remaining allocatable amount** | Available magnitude in the reconciliation purpose after active claims, subject to evidence eligibility. |
| **Exception** | An investigation record for an unmatched, ambiguous, partially matched, or inconsistent outcome. Its resolution records what happened and refers back to the evidence. |
| **Reconciliation reversal** | An authorized decision that undoes a previous confirmation and releases its allocations while retaining the original decision. A refund or reversal reported by a source is a financial record with its own provenance. |

## Preliminary model

These entities and relationships guide phase planning. Their schema, naming, and lifecycle details will be ratified in the implementation phases.

| Entity or value | Ownership and key relationships |
| --- | --- |
| `Organization` and `Membership` | Tenancy owns organization membership and each user’s role in that organization. |
| `DataSource` | Implemented organization-owned source identity. Includes classification, optional account label, currency and timezone defaults, and an active or archived state. The same source can contain multiple currencies. Archival preserves its identity and history. |
| `ImportBatch` | Implemented organization/source upload aggregate. Contains protected original-file metadata, canonical SHA-256 identity, lifecycle state, revision, and integrity outcome. A published batch pins the parser version, effective profile, structural metadata and source row revision. Cancellation and failure preserve the original. |
| `ImportRow` | Implemented immutable evidence record with tenant-qualified batch and stable source position. Ordered typed cells preserve original text, XLSX stored numeric lexemes, and sparse positions. Only a complete parse publishes rows. The validation revision links to that published parse. |
| `MappingTemplate` and `MappingVersion` | Implemented source-specific reusable templates with immutable versions and an exact structure signature. An archived template preserves every published version. |
| `ImportValidation` and `ImportValidationError` | A revision pins one published row set, a saved version or inline mapping, resolved settings and evaluator version. Completed counts and safe diagnostics are immutable. A Prepared batch identifies its successful confirmation revision and actor. |
| `FinancialTransaction` and `Money` | Transactions owns immutable primary magnitude, direction, currency and scale, civil date, source and optional trusted external key. Exact `Money` represents a signed minor-unit count inside the domain. |
| `TransactionObservation` and `NormalizationExecution` | An execution pins the Prepared evidence, normalization version and catalog edition. Each immutable observation links the published row, execution and any canonical transaction, with its outcome and any accepted optional facts. |
| Configuration version and run | Phase 4.1 implements typed immutable versions for an organization's oriented source pair and purpose. Runs with captured inputs and execution outcomes require separate approval. |
| Accepted match and participants (Phase 4 proposal) | Reconciliation owns authoritative decisions and their full-consumption claims, keeping future reversal provenance and proposals distinct. |
| `ExceptionCase` and `InvestigationNote` | Exceptions owns investigation status, classifications, resolution reasons, and notes linked to the relevant transactions, proposed matches, or runs. |
| `AuditEvent` | Audit records the organization, actor, action, affected identifiers, time, and reason where applicable. Access and retention follow the sensitivity of the underlying records. |

### Money and record interpretation

- Use exact integer minor units with an explicit supported currency code and pinned effective scale. Phase 3 proposes a signed Money value with primary transaction amounts persisted as nonnegative magnitude and separate direction. Preserve source text separately from its interpreted value. See [Transactions money design](TRANSACTIONS.md#3-exact-money-and-currency).
- Parse decimal text directly into integer minor units with an explicitly configured number format. Spreadsheet parsing must also deliver exact numeric values to normalization. Reject values that cannot be represented exactly at the supported scale or that exceed the supported range, including integer bounds for magnitude and aggregate calculations. The initial import policy performs zero rounding. Any future rounding requires a defined operation, scale, and mode with the pre-rounding value retained.
- Define what signs mean per source, including debit and credit fields, so a rule can compare expected financial directions across sources. Record source amount, sign, and date semantics in the normalization configuration. Preserve date-only values as dates and require explicit timezone interpretation for source timestamps that lack an offset when an instant is needed.
- Store allocations as positive magnitudes in the transaction’s currency. Remaining capacity is the transaction’s absolute reconcilable amount less active confirmed allocations. A zero amount has no allocatable capacity. Amount and currency comparisons use the rule’s direction and amount semantics explicitly.

### Provenance and repeat processing

- Keep original files in private storage and retain source row values and positions, the mapping and normalization versions, and the link from each accepted record to its evidence. Record rejected rows with structured errors visible to authorized users. Keep row values out of general application logs.
- Ingestion enforces one canonical batch per exact file hash in organization and source scope. A remap before preparation creates a new validation revision on the existing evidence. A correction after preparation requires an approved replacement policy with a recorded relationship to the original.
- Keep each source row by position through Phase 2 and preserve ambiguous duplicates for review. In Phase 3, prefer a stable external transaction identity when its source contract guarantees uniqueness. Otherwise use replay-safe source row identity, with separate review for possible overlap. Equal amounts, dates, and references can describe distinct transactions.
- Phase 2 passes interpreted decimal text, source positions and date, currency and direction semantics with the captured mapping. The Phase 3 proposal adds supported currency scales, range checks, source-scoped transaction identity and explicit rejection or conflict outcomes. A proposed published conflict or trusted-key rejection holds eligibility for new reconciliation while preserving the original transaction and prior decisions. See [Ingestion evidence](INGESTION.md#phase-3-integration-boundary) and [Transactions design](TRANSACTIONS.md).

### Matching and historical evidence

The [Phase 4.0 design](RECONCILIATION.md) proposes the rules below and the detailed purpose, publication and evidence policies. The [approval register](RECONCILIATION-DESIGN-DECISIONS.md) tracks which choices still require sign-off.

- Start with one-to-one matching on an exact mapped reference and normalized amount magnitude in the same currency, with explicit direction compatibility. Require a unique eligible counterpart for each side in the strategy’s input set and enough available capacity to allocate both amounts in full. Record the strategy and conditions that justified confirmation. Route missing references or competing candidates to review as appropriate for the rule.
- Select candidates within captured organization, source, currency, and eligibility boundaries. Evaluate strategies in their captured order and use a stable evaluation order. Record ambiguity or candidate-search limits explicitly when a rule cannot establish a unique result. Later grouped strategies need explicit size and search limits.
- Capture configuration and evaluator versions, both source publication cutoffs and the allocation revision of the selected purpose. Preserve accepted decisions, bounded candidate evidence and any conflict found at Apply. A historical evaluation replays the captured decision inputs. A new execution captures current state.
- A match proposal records the intended allocations and its evidence. Confirmation checks the current state and commits the financial change. An authorized manual confirmation can resolve a missing or ambiguous reference for an otherwise eligible full one-to-one match with exact same-currency amounts and compatible directions. Manual confirmation and reversal record the actor and reason. Exception resolution records investigation and disposition. It changes allocations only through the corresponding reconciliation operation.

### Atomic confirmation and reversal

- Commit each decision and its audit with its allocations in a single transaction. The Phase 4.0 design proposes locking both scoped sources in stable order, rechecking current published holds, and enforcing available capacity under a purpose lock. Live failures remain visible as outcomes of the attempted proposal. See the [proposed concurrency protocol](RECONCILIATION.md#9-commit-time-concurrency-protocol).
- Use tenant-aware foreign keys and uniqueness constraints to enforce relationship integrity and idempotency. The proposed initial confirmation consumes each positive transaction in full and permits a single active claim in a purpose. A future partial model would need a transactional sum ceiling and an approved residual policy.
- Use a durable operation key so a retried confirmation, import, or run can resume incomplete work or return its recorded outcome. A reversal preserves the original allocations and decision, records the reversal once, and restores capacity in the same transaction. Expose reversal history in subsequent review and reporting.

## Open design questions

- Which currencies and maximum amounts belong in the initial supported set, and which metadata source provides minor-unit scales?
- Which sign, date, and timezone mappings are required by the first real customer files? Which formats represent separate gross, net, and fee values?
- What external keys are dependable per source? How should operators correct a prepared dataset or supersede a normalized record with existing allocations? See the [Phase 2 approval questions](PHASE-2-STATUS.md#outstanding-product-decisions).
- What evidence should be retained for candidate selection, historical replay, and rejected rows, and what retention periods govern raw uploads, normalized records, and audit history?
- Which tenant roles can confirm, reverse, or resolve financial decisions? Which actions require a second reviewer?
- Which partial or grouped cases enter the first release after deterministic one-to-one matching? How should zero-value, refund, and settlement records participate?

See [Product scope](PRODUCT.md), [Application architecture](ARCHITECTURE.md), [Delivery roadmap](ROADMAP.md), and [Architectural decisions](DECISIONS.md).
