# Engineering workflow

## Start and resume

Compare the requested baseline with `git rev-parse HEAD` and `git status --short --branch`. Inspect relevant staged and unstaged diffs. Resolve material discrepancies before dependent edits. Never reset someone else's work.

Start with the acceptance criteria. Search by symbol, requirement or heading and read bounded sections of the owning documents, implementation and nearby tests. Reuse existing utilities and patterns. Reopen files only for changed state, missing context or verification. Follow historical links when a claim needs evidence.

For interrupted phase work, read the latest applicable status before editing. Resume outstanding units and record why any completed unit must be repeated. Stop at the approved boundary. If measurements disprove a hypothesis, report the evidence and uncertainty. Obtain approval before pursuing a different investigation or activating a prototype.

## Protect data and evidence

Verify effective database, cache, queues, worker targets and storage paths before running mutating checks. Use disposable isolated resources, including separate scratch paths. Never reset, seed over, flush or delete development data, private originals, existing queues, volumes or prior artifacts. Remove only resources created for the task after preserving evidence. See [local setup and test isolation](../README.md).

Keep complete test logs, benchmark results and diagnostic artifacts in a private persistent location outside the checkout, separated by run. Capture both output streams and the original exit status before summarizing. Check capture failures too. With pipelines, enable `pipefail` and retain each command's status. Propagate failures. Inspect details for failures and investigations. Report successful commands by result and relevant counts or measurements. Retain failed attempts and explain reruns without exposing sensitive data.

## Verification

Choose checks by assignment and risk. Existing acceptance criteria and inherited release gates always apply at their designated milestones. For Phase 4 consult the [commercial gates](PHASE-4-ROADMAP.md#retained-commercial-gates) and applicable [4.7 checkpoints](PHASE-4.7-ROADMAP.md).

- **Documentation only** — Check formatting, whitespace, changed links and consistency with governing requirements.
- **Targeted implementation** — Run focused Pest regressions and applicable formatting, static analysis, type and build checks. Preserve assertions.
- **Performance investigation** — Compare controlled microbenchmarks and representative workloads against the approved baseline. Record inputs, environment, repetitions, variability and correctness checks.
- **Implementation acceptance** — Run required full regressions on the candidate, including bounded suites where specified. Verify exact financial equivalence for behavior-preserving changes and approved expected outcomes for intentional changes.
- **Final qualification** — Verify maximum volumes, concurrent workloads, recovery, resource limits and deployment including rollback or repair. Document every unmet gate.

Cover affected business-critical paths with Pest. Exercise tenant isolation through direct requests, jobs and database relationships. Test persistence guarantees, retries, locking and concurrency on PostgreSQL.

During experiments, rerun affected checks. Reserve full suites and maximum-volume runs for required gates or a specific diagnostic need. Reuse evidence only when the candidate, inputs, environment and criteria remain applicable and the gate allows it. Record blocked or skipped checks explicitly.

## Records and handoff

At implementation phase start, create or update `docs/PHASE-<number>-STATUS.md` with independently verifiable units mapped to acceptance criteria. Update immediately after each unit and whenever a blocker changes verification. Separate implementation from successful verification. Close only after evidence covers every mandatory criterion and required approvals are in place.

Keep each material decision and rationale in [DECISIONS.md](DECISIONS.md), linking existing specialist records instead of copying them. Preserve historical reports. Keep detailed benchmark evidence separately and link it from the checkpoint. Use one concise report covering changed files and requirements, decisions, checks and results, measured evidence, risks, blockers, outstanding work and next recommended action. Reference that record in handoffs. Routine maintenance needs no phase file.

For authorized commits, stage only intended paths or hunks. Review the staged diff and run `git diff --cached --check`. Use normal `git commit`. Husky runs staged Pint and Prettier via lint-staged. Restore missing hooks with `npm run prepare`. Fix failures and retry without bypassing hooks. Verify the resulting diff, hash and working tree, including any formatter edits.

## Task prompt template

Follow [AGENTS.md](../AGENTS.md) and its linked workflow. Supply only task-specific details.

```text
Objective:
Approved baseline (commit):
Relevant references (sections or paths):
Authorized scope and exclusions:
Task-specific constraints:
Acceptance criteria and required evidence:
Deliverables and commit expectations:
Stopping condition:
```
