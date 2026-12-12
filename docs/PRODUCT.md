# Financial Reconciliation SaaS

## Product vision

Help finance and operations teams compare financial records from independent systems, identify corresponding transactions, and investigate discrepancies. Each result should be traceable to original records and to the rules or human decisions that produced it. The platform analyzes financial records supplied by customers.

The first release targets workflows such as comparing orders with payment receipts, delivery records with cash-on-delivery remittances, and internal ledger exports with provider statements. Provider-independent imports let customers start with exports they already have.

## Target customers

| Customer                                        | Representative workflow                                                        |
| ----------------------------------------------- | ------------------------------------------------------------------------------ |
| E-commerce and small or medium-sized businesses | Compare exports from orders, an accounting system, or a payment provider.      |
| Accounting firms                                | Reconcile records for multiple clients in separately authorized organizations. |
| Logistics and cash-on-delivery companies        | Compare delivery and collection records with remittance statements.            |
| Businesses using multiple payment providers     | Reconcile independent provider exports against internal records.               |

Future customers may include fintech companies, marketplaces, remittance companies, and enterprise finance teams. Their integration, volume, and control requirements can inform later phases.

## Core workflow

1. Register, create or join an organization, and invite colleagues with appropriate permissions.
2. Configure data sources for the independent systems to compare. Upload a CSV or Excel file, map its columns, and preview the proposed normalization.
3. Validate and import records. Review invalid rows and suspected duplicates, with each result traceable to its source file and row.
4. Configure a reconciliation rule and start a run for two selected sources and an explicit scope. Retain the rule configuration and run history.
5. Review automatically confirmed matches and investigate unmatched or ambiguous records. Inspect original evidence, classify discrepancies, and record notes.
6. Confirm eligible proposals or create an authorized manual match. Resolve discrepancies or reverse a previous decision with a recorded reason and an audit trail.
7. Review and export reconciliation results and revisit historical runs and privileged actions.

## Initial MVP

The first usable release completes the above workflow through Phase 7. Phase 8 adds commercial controls, and Phase 9 defines the production release gate. The matching and file-format boundaries below are proposed for architecture review before implementation.

| Area                            | MVP scope                                                                                                                                                                                                                                                                                             |
| ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Public website                  | Product overview, use cases, pricing information, sign-in, registration, organization onboarding, and legal and informational pages.                                                                                                                                                                  |
| Customer workspace              | Organization creation and selection, scoped membership, invitations, and permission-gated access to records, reconciliation, reports, and audit history.                                                                                                                                              |
| Data sources and ingestion      | Independently configured data sources, asynchronous CSV and `.xlsx` import, saved mappings, validation previews, import history, duplicate protection, and preserved source evidence.                                                                                                                 |
| Transactions                    | Immutable normalized amounts, explicit currencies, financial dates and references, source traceability, and searchable records. Multiple currencies can coexist within an organization.                                                                                                               |
| Automatic reconciliation        | Deterministic full one-to-one matching of eligible records within an explicit two-source run scope. The initial strategy requires the same currency, exact amounts under configured source direction conventions, and matching normalized references. Contested candidates stay available for review. |
| Exceptions and manual decisions | Review unmatched and ambiguous records, examine evidence, classify discrepancies, record notes, and confirm or reject proposals. Authorized users can create eligible full one-to-one matches for exact same-currency amounts, resolve exceptions, and reverse prior decisions with an audit trail.   |
| Reports and operations          | Run history, result and exception summaries, spreadsheet-safe CSV exports, and a separately authorized platform panel foundation. Commercial operations follow in Phase 8, and production health and job monitoring follow in Phase 9.                                                                |

Customer operators need clear statuses, legible amounts and currency codes, effective filtering and search, accessible forms, and actionable validation errors. The initial interface uses English and supports a later Arabic translation and right-to-left layout.

## Excluded from the initial MVP

- Payment processing, custody, and transfer of customer funds are outside the product's purpose.
- Native bank or provider integrations, real-time feeds, customer-facing APIs, and scheduled customer reconciliation.
- Grouped or partial allocations, fee adjustments, amount and date tolerances, automated refund and reversal linking, settlement batch matching, and automated overpayment diagnosis.
- Cross-currency matching and exchange-rate handling. Any future cross-currency workflow requires explicit conversion rules.
- AI-based matching, legacy or macro-enabled Excel formats, and payment-provider billing integrations.

## Commercial scope

Subscription plans may control monthly import volume, data source counts, member counts, scheduled reconciliation, advanced matching, API access, and reporting capabilities. Billing and entitlements own these limits. Financial processing continues to follow the same domain rules across plans. Phase 8 covers plan definitions, usage tracking, and entitlement enforcement. Payment-provider billing integration requires a separate instruction.
