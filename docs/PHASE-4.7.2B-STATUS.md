# Phase 4.7.2B status

## Phase 4.7.2B.2 deferred audit witness

The checkout was clean at approved baseline `3a8bca820f26d33f2e69ab20b1a054d137da84ce`. The prototype investigation is complete and the proposed migration awaits architectural approval.

| Acceptance unit                                                        | Status                                                                                                                                                                                                                   |
| ---------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Actual COMMIT plans with missing, stale and refreshed audit statistics | Materialization and a cached ordered lookup retained broad scans. Replanning just the exact-key audit read used the partial unique index with zero filtered rows at 1,000–8,000 history rows in both pre-analyze states. |
| Paired 10,000-record worker comparison and durable equivalence         | Apply fell from 63.764 s to 40.686 s. Both arms passed the accounting oracle and matched all 14 durable relation digests and both checked originals.                                                                     |
| Invalid audit witnesses, rollback and focused PostgreSQL integrity     | Each arm rejected 16 negative cases at COMMIT, preserved the full page snapshot, accepted the valid retry and passed 38 focused PostgreSQL tests with 385 assertions.                                                    |
| Evidence, migration disposition and architectural handoff              | Forward and rollback SQL rehearsed on the candidate clone. The review SQL remains under profiling. [Investigation and migration proposal](PHASE-4.7.2B-APPLY-INVESTIGATION.md#phase-472b2-deferred-audit-witness)        |

Plans and benchmark evidence are retained in the private `apply-472b2.D0dPBa` desktop folder. Full regression, maximum-volume qualification and deployment gates remain open.

## Phase 4.7.2B.1 Apply investigation

Phase 4.7.2B.1 investigated Apply at approved baseline `e644068799c1685fc5c6d4430ac44dd134a5ff42`. The checkout matched the baseline and was clean at investigation start. Investigation complete. Architectural review is pending. [Investigation and evidence](PHASE-4.7.2B-APPLY-INVESTIGATION.md)

| Acceptance unit                                                                                         | Status                                                                                                                                                                                                                                               |
| ------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Capture nested deferred SQL in real 10,000-record Apply transactions and explain the measured variation | Reproduced the actor-history scan and captured the same backend switching to the exact audit index around auto-analyze. A read-only audit witness variant bounded metadata checks but still chose a broad organization index in the earliest replay. |
| Isolate an exact-key reciprocal lookup and compare it with baseline                                     | The plain join regressed in the 131-pair replay. The bounded batch reduced live proposal shared hits by 43% and failed to improve representative timing. Recommend leaving both variants at the experimental stage.                                  |
| Verify exact committed results and affected PostgreSQL integrity paths                                  | All three clean runs passed the accounting oracle and matched 14 durable relation digests. Baseline and both reciprocal variants each passed 38 focused PostgreSQL tests with 385 assertions.                                                        |
| Retain raw evidence separately and commit diagnostic utilities and records                              | Raw plans, benchmarks, logs and exit statuses are in the private `apply-472b1.DoRz2n` desktop evidence folder. The committed changes are scoped to profiling utilities and investigation records.                                                    |

Recommend reviewing only the deferred audit witness for implementation. Validate exact audit access during actual COMMIT with stale and refreshed statistics. Existing qualification and deployment gates remain open.
