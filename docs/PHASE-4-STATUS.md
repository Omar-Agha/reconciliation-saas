# Phase 4 status

Phase 4.0 began at the approved checkpoint `9678344ed3f6bd96094d10ce5a2789074febee6c`. Phase 3 is approved for continued development and its commercial release gates remain open. Phase 4.0 was approved for the exact-reference configuration foundation at `0470f81a5076096194f9602f9db2f02b1f92db7d`. See [Phase 4.1 status](PHASE-4.1-STATUS.md) for implementation and verification.

The starting working tree had unrelated edits in `AGENTS.md`, `app/Filament/Customer/CustomerAccess.php`, `app/Filament/Customer/Resources/ImportBatchResource/Pages/ViewImport.php`, `app/Providers/HorizonServiceProvider.php` and `bootstrap/providers.php`.

| Unit | Deliverable | Verification |
| --- | --- | --- |
| Repository review | Confirmed baseline, ownership, published data, locking, authority and existing release gates | Read the repository references and traced the two-source query, history projections, normalization publication, tenant authority, audit, schema and recovery. Starting non-documentation diff SHA-256 is `653358fd32515df82f13388fbf43a0864a4f5d5c21695f7e6f0255196aa72322`. Existing Phase 3 test and timing results are inherited. |
| Domain and execution design | Completed `RECONCILIATION.md` with the commercial boundary, domain vocabulary, financial policy, exact lock order, PostgreSQL model, recovery, results, customer workflow and 26 scenarios | Compared the proposal with existing DTOs, composite keys, authorization and PostgreSQL 18 row-lock and snapshot semantics. A standalone design oracle checked all 19,683 three-by-three two-tier candidate graphs at caps 1, 2 and 8, including reversed traversal. |
| Invariants and decisions | Completed `RECONCILIATION-INVARIANTS.md` and `RECONCILIATION-DESIGN-DECISIONS.md` | Traced 20 financial invariants and 15 approval decisions to failure cases, proposed ownership and application/PostgreSQL verification. |
| Implementation roadmap and integration | Completed `PHASE-4-ROADMAP.md` and aligned `ARCHITECTURE.md`, `DOMAIN.md`, `ROADMAP.md` and `DECISIONS.md` | Verified 4.0–4.7 coverage, dependencies, automated and manual acceptance, approvals, inherited commercial gates and local documentation links. |
| Design handoff | Completed design and consistency review for architectural approval | Checked Markdown table shape and whitespace, documentation links and deliverable counts, plus the unchanged starting non-documentation diff. Phase 4 implementation, PostgreSQL race tests and performance targets await approval and later checkpoints. |

Phase 4.2 is approved for the exact run-admission and input-loading boundary at `b63e5fd9d40d47f648ea22992cebfaf6afd07604`. See [Phase 4.2 status](PHASE-4.2-STATUS.md) for implementation and verification. Phase 4.3 requires separate architecture approval and authorization.
