# Phase 5.0 design handoff

**Awaiting architectural review.** Started on clean `main` at the approved Phase 4 development closure `979eb5a`. This checkpoint proposes the Phase 5 architecture only. Phase 5.1 has not started.

## Review package

| Requirement                                  | Record and outcome                                                                                                                                                                                                                                                                                                                                                                       |
| -------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Customer scope, ownership and recurring work | [EXCEPTIONS.md](EXCEPTIONS.md) defines intake from findings or matches, stable subjects, case transitions, evidence access, role limits, Filament actions and worked financial examples. [DOMAIN.md](DOMAIN.md#phase-5-proposal) and [ARCHITECTURE.md](ARCHITECTURE.md#proposed-phase-5-boundary) link the boundaries.                                                                   |
| Financial integrity and persistence          | [PHASE-5-ARCHITECTURE.md](PHASE-5-ARCHITECTURE.md) specifies proposal, rejection, confirmation and reversal, PostgreSQL proofs, permissions, retry identity, lock order, provenance and backward-compatible history requirements.                                                                                                                                                        |
| Structural competition                       | [RECONCILIATION.md](RECONCILIATION.md#11-worked-financial-scenarios) corrects scenario 13 and the ambiguity summary against the [closure evidence](PHASE-4.7.4-STATUS.md) and [evaluator](../app/Modules/Reconciliation/Matching/ExactReferenceV1.php). The [commercial register](PHASE-4-COMMERCIAL-GATES.md) retains the representative-export walkthrough and all release conditions. |
| Decisions and gates                          | [DECISIONS.md](DECISIONS.md#d049--phase-50-exception-management-and-manual-reconciliation) records the six recommendations and trade-offs. [ROADMAP.md](ROADMAP.md#phase-5--exception-management-and-manual-reconciliation) records Phase 4 approval and links the [Phase 5 checkpoints](PHASE-5-ROADMAP.md).                                                                            |

## Verification and limits

Reviewed the product and domain scope, module owners, Phase 4 handoff, R01–R20, commercial gates, permission mapping, evidence projections, Apply and history contracts, migration guards and existing fixture expectations. Prettier and whitespace checks passed for the documentation. Checked 73 new local links, including 27 heading targets. Compared all 18 commercial gates with the baseline. Only the scenario 13 instruction changed in that register.

Recalculated the 11-row Orders and Stripe fixture in USD minor units. Source totals are 150000 and 199500, automatic allocation is 60000 per side and the signed discrepancy is −500. The proposed manual choice increases active allocation to 90000 per side and reversal returns it to 60000. These are expected results for future tests.

No application, migration, engine, fixture or development data changes. Runtime suites, browser tests, database drills and benchmarks are outside this documentation checkpoint.

## Review requested

Decide [5A–5F](DECISIONS.md#d049--phase-50-exception-management-and-manual-reconciliation) before authorizing 5.1. On-demand intake leaves initial triage to reviewers. Single-operator confirmation relies on the quality of human corroboration. Unchanged-cutoff checks may require repeat runs. A reversal can be followed by another eligible match. The existing readers and guards require explicit compatibility work before any financial rollout. Commercial release and all inherited gates remain open.
