# Phase 3.6.1 recovery and development closure

Approved starting checkpoint `9e546e1a947ebeb12a860ef8cd6bf77f1a191997`. Phase 3.6's financial correctness, normalization performance, customer read improvements and published input boundary were accepted. This checkpoint addresses recovery timing. The [Phase 3.6 review](PHASE-3.6-REVIEW.md) retains the broader findings and release gates.

The scheduler implementation and its PostgreSQL tests are in `2696acbc92186a740a5f978b66497e0a2ca6e00e`.

## Recovery mechanism

PostgreSQL sets `lease_until` and `next_dispatch_at` from its clock at claim acquisition. A worker killed before committing progress leaves the source head `processing`. Queue redelivery cannot renew or replace that claim by itself. After lease expiry, `NormalizationLifecycle::recoverOrDispatch` locks the applicable source and execution, verifies expiry and source order, and records the failed attempt. With no committed progress it releases the claim to `pending` with both `available_at` and `next_dispatch_at` set from PostgreSQL time plus the existing no-progress backoff. A subsequent eligible sweep reserves delivery for 75 seconds and pushes the identifier-only job after commit. A capable worker must then obtain the live replacement claim. A recovered claim that advanced its cursor bypasses the no-progress backoff and can reserve in the recovery sweep.

The 180-second target starts at interruption and ends when the worker obtains its replacement PostgreSQL claim. It includes the lease remainder, both scheduler waits as applicable, backoff, enqueue, Redis delivery, and claim acquisition. Final publication is timed separately. Missing delivery with no live claim waits for the current 75-second reservation to expire. Redis outage results report elapsed time from interruption and separately from restoration. The acceptance assumption is a functioning scheduler, PostgreSQL, Redis and an available compatible worker.

| Scheduling cadence |                                                         First no-progress retry |        Second no-progress retry |            Committed progress |
| ------------------ | ------------------------------------------------------------------------------: | ------------------------------: | ----------------------------: |
| Minute             | Up to roughly 255 s before delivery, using a full lease and two 60 s alignments | Roughly 270 s in the same model | Roughly 180 s before delivery |
| 15 seconds         |                                                   Roughly 165 s before delivery |   Roughly 180 s before delivery | Roughly 135 s before delivery |
| 10 seconds         |                                                   Roughly 155 s before delivery |   Roughly 170 s before delivery | Roughly 130 s before delivery |

These are conservative nominal timing budgets rather than measured maximums. With regular sweeps, the backoff may expire just after a tick because it starts inside the recovery transaction. Real sweep gaps, database contention, pending broker work and PHP process startup add time. The 15-second cadence leaves no margin for the later retry. The ten-second candidate leaves ten seconds in the nominal model without shortening the lease, changing the failure budget or anchoring backoff to a different instant.

## Scheduling change

`routes/console.php` registers `Schedule::command(DispatchPendingNormalizations::class)->everyTenSeconds()->runInBackground()` before the minute jobs. This gives recovery the first launch at the minute boundary. Laravel launches the PHP dispatcher as a background command so one normalization sweep can finish independently of future ticks. Each invocation performs one due scan with the existing PostgreSQL 500 ms lock and 3 s statement deadlines, orders by dispatch due time and ID, and considers at most 100 source heads. The scan carries three identifiers and releases its transaction before iterating. Each per-head operation rechecks status, revision, due times, lease and source order under the existing locks. An acquisition may skip a locked head. An ordinary scan failure emits `normalization.recovery_scan_unavailable` and the next invocation can retry. Delivery exceptions retain the committed reservation deadline. The ingestion registrations keep their existing cadence and overlap controls.

The normalization schedule uses no scheduling mutex. Two command processes can consider the same due ID and PostgreSQL serializes its reservation. An expired unadvanced claim increments the no-progress budget once. A duplicate broker job cannot claim during backoff, advance a cursor under an old token or revision, or republish a completed execution. After two no-progress backoffs of 15 and 30 seconds, the third failure records `retry_exhausted` and its failure audit. That head remains unpublished and blocks its source. Other sources can remain eligible. The 60-second job timeout, 70-second Horizon supervisor timeout, 90-second broker retry-after, 120-second lease and 75-second reservation are unchanged.

## Operations

- Locally run `php artisan schedule:work` continuously alongside Horizon. `php artisan schedule:list` reports a minute cron expression with a `10s` repeat for normalization. `ingestion:verify-pending`, `ingestion:parse-pending` and `ingestion:validate-pending` still run once a minute.
- In production run Laravel's normal `schedule:run` entry point every minute, or supervise `schedule:work`. A sub-minute `schedule:run` invocation stays alive through its minute. Allow background PHP children to execute and give the scheduler time to finish during shutdown. Use the same application, database, queue and shared schedule cache configuration for the CLI and the deployment procedure.
- After deployment, run `php artisan schedule:interrupt` against the schedule's shared cache so in-progress minute loops stop launching work from older code. Existing dispatched tasks retain their own lifecycle. Recycle Horizon if its loaded code needs to change. Resume the next scheduler minute and confirm worker availability. [Laravel 13 task scheduling](https://laravel.com/docs/13.x/scheduling)
- Track actual sweep gaps and due head age alongside `normalization.recovery_scan_unavailable`, `normalization.recovery_unavailable` and `normalization.dispatch_failed`. The target assumes scheduler ticks can run, including through the minute boundary. A paused or suspended host, an unavailable schedule cache, unrelated foreground work delaying the Laravel loop, database locks, a broker outage or an occupied worker can widen the timing. One dispatcher command failure does not acquire a persistent scheduler mutex. An operator can run the normal `transactions:normalize-pending` command under the existing authority.

## Measurement method

Disposable PostgreSQL 18.7 and AOF-enabled Redis 8.12.0 ran in Docker. A local PHP 8.5.12 runtime used Xdebug off and a 128 MiB worker allocation cap. Each cadence used a dedicated database and Redis prefix, an isolated private disk, the actual Laravel schedule and actual Horizon workers. The exploratory code copy altered only the interval from the ten-second candidate to 15 seconds. The drill used `schedule:work` with the Redis-backed scheduler cache and did not update lease deadlines or advance clocks. The bounded timing probes logged identifiers and timestamps, no financial cell data or tokens.

A temporary PostgreSQL trigger captured committed state transitions, due times and lease expiry. Worker markers at the actual code boundaries signaled the harness, which read committed state on an independent connection and killed only the marked worker. The dispatch trace recorded entry and return from the Redis push. Horizon recorded its job reservation. Worker claim hooks recorded the return of the claim transaction. Publication time and counts came from PostgreSQL. Trace copies, markers and triggers are disposable test instrumentation.

The first test observed a shared 80-second scheduler gap with a confirmed host idle sleep. That attempt remains evidence of the effect of scheduler unavailability, and its longer durations are recorded separately. A temporary process-scoped idle-sleep assertion kept the host awake during the independent liveness rerun. None of the drill clocks, leases or scheduler delays were adjusted.

## Recovery results

| Interruption                                               |                 Phase 3.6 minute scheduler | Phase 3.6.1 continuously running ten-second scheduler                                                                                        |
| ---------------------------------------------------------- | -----------------------------------------: | -------------------------------------------------------------------------------------------------------------------------------------------- |
| Worker killed just after a claim, no progress              |                                  218.270 s | 149.054, 143.191 and 148.428 s                                                                                                               |
| Worker killed in its first page transaction                |                                  217.800 s | 149.056, 143.048, 147.490, 145.531 and 141.355 s                                                                                             |
| Worker killed after a committed page                       |                                  156.763 s | 128.633 s                                                                                                                                    |
| Worker killed during publication                           |                                  156.213 s | 128.579 s                                                                                                                                    |
| Worker killed after publication and before acknowledgement |                          Already published | Already published. A real broker redelivery entered the handler and took no claim.                                                           |
| Lost Redis delivery after admission                        |                                  106.639 s | 132.111 s with multiple worker kills on the same queue. Of this, 52.188 s elapsed in Redis before Horizon reserved the replacement delivery. |
| Redis outage and restart                                   | 130.234 s after restoration to publication | 81.343 s from restoration to claim and 81.443 s to publication. The interruption-to-claim interval was 83.896 s.                             |
| Second consecutive no-progress retry                       |                    Inherited database test | 169.687 and **170.127 s** to the replacement claim.                                                                                          |

**The maximum observed ten-second replacement time with a continuously running scheduler was 170.127 seconds.** In that sample the lease expired 0.463 s after one sweep and the second-backoff deadline landed 0.169 s after another. Detection took 9.381 s after expiry, the existing backoff took 29.997 s, and dispatch reservation took another 10.090 s after eligibility. The other second-backoff run reached 169.687 seconds, with expiry 0.483 s and eligibility 0.289 s after their closest preceding sweeps. The dedicated alignment drills with Horizon's standard three-second idle poll also placed one lease close to the next tick, yielding a much shorter discovery wait. The main awake ten-second run had sweep gaps of 9.424–10.355 s, median 10.015 s. These samples do not establish an unconditional maximum.

At 15 seconds, a second retry took **180.068 seconds** in a continuously running part of the exploratory run. Its lease expired 0.529 s after a sweep. PostgreSQL detected it 14.363 s later and set its 30-second backoff. Eligibility fell 0.160 s after a sweep, and the next reservation took 15.379 s. Another awake 15-second run obtained the second replacement in 164.155 s when the backoff deadline fell shortly before its eligible sweep. The later retry is the reason to choose ten seconds.

The first combined experiment included an 80-second gap between scheduler launches and a recorded host idle sleep from 15:00:43 to 15:01:19. The host resumed after the minute boundary and `schedule:work` next launched at 15:02. The ten-second no-progress examples in that experiment reached 198.880 s and the 15-second examples reached 209.140 s. The table below labels those separately. The interval is included in those wall times. The independent awake run is the one assessed against the functioning-scheduler target.

At the third no-progress expiry, the head recorded `retry_exhausted`, three consecutive failures, one failure audit and zero financial outcomes or publication audits. Its follower still had no claim or cursor. An independent source had already claimed at 15:05:13.227 and published seven outcomes and one audit at 15:05:13.362. A member-authorized retry advanced the failed head to revision 2. It entered Redis at 15:12:41.500, claimed at 15:12:41.760 and published 24 outcomes and one audit at 15:12:41.829. An extra revision 1 message entered the worker at 15:12:41.839 without a new claim. The follower's first claim was at 15:12:51.990 and published two outcomes and one audit at 15:12:52.062. The broker redelivered the post-publication job to a worker at 15:06:43.754, with its original 23 outcomes and one audit intact.

Deliberately delivered same-revision duplicates entered the worker during backoff without obtaining an early claim. The first-page kill left zero committed outcomes. The kill after the first page commit kept exactly 32 private outcomes. The publication kill kept all 21 private outcomes with zero successful publication audits. Independent PostgreSQL reads across the drill databases found one outcome per input row and one successful audit for every published execution, with no later source sequence published ahead of an earlier one. The PostgreSQL regression also exercised attempts to commit under expired leases, stale tokens and older revisions.

### Timestamp traces

Times are on 2026-12-06 in Damascus time (UTC+03). Detection is the PostgreSQL transition for a recovered or exhausted claim. Database reservation is the committed update that suppresses another dispatch for 75 seconds. Redis enqueue is the dispatch return. An asterisk marks worker entry when the earlier Horizon reservation was overwritten by a redelivery or missing from retention. Final publication on the first attempt of a repeatedly killed execution is the same terminal publication as its last attempt. The third failed attempt has no replacement or publication under revision 1.

#### Ten-second sweep, continuously running host

| Boundary / attempt                           | Interruption | Lease expiry | Detection    | Eligible     | DB reservation | Redis enqueue | Horizon reserve / worker entry | Replacement claim | Final publication | Claim s | Outcomes / audits |
| -------------------------------------------- | ------------ | ------------ | ------------ | ------------ | -------------- | ------------- | ------------------------------ | ----------------- | ----------------- | ------: | ----------------- |
| After claim, first alignment / 1             | 15:05:12.318 | 15:07:12.233 | 15:07:20.782 | 15:07:35.779 | 15:07:40.903   | 15:07:40.944  | 15:07:41.357                   | 15:07:41.372      | 15:07:41.439      | 149.054 | 14 / 1            |
| Inside first page, first alignment / 1       | 15:05:12.415 | 15:07:12.248 | 15:07:20.861 | 15:07:35.860 | 15:07:40.951   | 15:07:40.955  | 15:07:41.449                   | 15:07:41.471      | 15:07:41.530      | 149.056 | 15 / 1            |
| After committed page / 1                     | 15:05:12.487 | 15:07:12.249 | 15:07:20.881 | 15:07:20.881 | 15:07:20.885   | 15:07:20.890  | 15:07:21.050                   | 15:07:21.120      | 15:07:21.319      | 128.633 | 37 / 1            |
| During publication / 1                       | 15:05:12.542 | 15:07:12.241 | 15:07:20.793 | 15:07:20.792 | 15:07:20.800   | 15:07:20.842  | 15:07:21.048                   | 15:07:21.121      | 15:07:21.304      | 128.579 | 21 / 1            |
| Exhaustion run / 1                           | 15:05:13.296 | 15:07:13.205 | 15:07:20.925 | 15:07:35.925 | 15:07:40.964   | 15:07:40.968  | 15:07:41.458*                  | 15:07:41.479      | 15:12:41.829      | 148.183 | 24 / 1            |
| After publication before acknowledgement / 1 | 15:05:13.411 | —            | —            | —            | —              | —             | —                              | —                 | 15:05:13.364      |       — | 23 / 1            |
| After claim, second alignment / 1            | 15:05:18.289 | 15:07:18.238 | 15:07:20.959 | 15:07:35.958 | 15:07:40.974   | 15:07:40.979  | 15:07:41.457                   | 15:07:41.479      | 15:07:41.546      | 143.191 | 17 / 1            |
| Inside first page, second alignment / 1      | 15:05:18.502 | 15:07:18.401 | 15:07:20.993 | 15:07:35.993 | 15:07:40.984   | 15:07:40.987  | 15:07:41.539                   | 15:07:41.549      | 15:07:41.599      | 143.048 | 18 / 1            |
| Later-backoff run / 1                        | 15:06:13.805 | 15:08:13.587 | 15:08:20.835 | 15:08:35.832 | 15:08:41.145   | 15:08:41.185  | 15:08:41.271*                  | 15:08:41.295      | 15:11:31.280      |  147.49 | 19 / 1            |
| Exhaustion run / 2                           | 15:07:41.641 | 15:09:41.473 | 15:09:50.854 | 15:10:20.850 | 15:10:30.940   | 15:10:30.981  | 15:10:31.749*                  | 15:10:31.768      | 15:12:41.829      | 170.127 | 24 / 1            |
| Later-backoff run / 2                        | 15:08:41.496 | 15:10:41.285 | 15:10:51.207 | 15:11:21.204 | 15:11:30.992   | 15:11:31.033  | 15:11:31.115                   | 15:11:31.183      | 15:11:31.280      | 169.687 | 19 / 1            |
| Exhaustion run / 3                           | 15:10:31.836 | 15:12:31.760 | 15:12:40.930 | —            | —              | —             | —                              | —                 | —                 |       — | 0 / 0             |
| Lost delivery / 1                            | 15:04:01.491 | —            | 15:05:21.281 | 15:05:16.041 | 15:05:21.281   | 15:05:21.305  | 15:06:13.493                   | 15:06:13.603      | 15:06:13.724      | 132.111 | 13 / 1            |

#### Ten-second sweep, additional alignment cases and standard idle poll

| Boundary / attempt               | Interruption | Lease expiry | Detection    | Eligible     | DB reservation | Redis enqueue | Horizon reserve / worker entry | Replacement claim | Final publication | Claim s | Outcomes / audits |
| -------------------------------- | ------------ | ------------ | ------------ | ------------ | -------------- | ------------- | ------------------------------ | ----------------- | ----------------- | ------: | ----------------- |
| After claim, near early tick / 1 | 15:09:12.947 | 15:11:12.892 | 15:11:20.977 | 15:11:35.974 | 15:11:41.126   | 15:11:41.163  | 15:11:41.251                   | 15:11:41.374      | 15:11:41.510      | 148.428 | 6 / 1             |
| Inside first page, midcycle / 1  | 15:09:15.988 | 15:11:15.886 | 15:11:20.989 | 15:11:35.988 | 15:11:41.169   | 15:11:41.173  | 15:11:41.460                   | 15:11:41.519      | 15:11:41.601      | 145.531 | 7 / 1             |
| Inside first page, late tick / 1 | 15:09:20.179 | 15:11:19.952 | 15:11:21.000 | 15:11:35.999 | 15:11:41.180   | 15:11:41.183  | 15:11:41.522*                  | 15:11:41.534      | 15:11:41.603      | 141.355 | 8 / 1             |

#### Fifteen-second sweep, continuously running host

| Boundary / attempt    | Interruption | Lease expiry | Detection    | Eligible     | DB reservation | Redis enqueue | Horizon reserve / worker entry | Replacement claim | Final publication | Claim s | Outcomes / audits |
| --------------------- | ------------ | ------------ | ------------ | ------------ | -------------- | ------------- | ------------------------------ | ----------------- | ----------------- | ------: | ----------------- |
| After claim / 1       | 15:04:17.378 | 15:06:17.250 | 15:06:31.326 | 15:06:46.326 | 15:07:01.277   | 15:07:01.293  | 15:07:01.312                   | 15:07:01.511      | 15:07:01.889      | 164.133 | 11 / 1            |
| Inside first page / 1 | 15:04:17.544 | 15:06:17.248 | 15:06:31.296 | 15:06:46.291 | 15:07:01.131   | 15:07:01.246  | 15:07:01.313*                  | 15:07:01.407      | 15:09:46.146      | 163.863 | 16 / 1            |
| Inside first page / 2 | 15:07:01.908 | 15:09:01.373 | 15:09:15.718 | 15:09:45.715 | 15:09:45.914   | 15:09:45.958  | 15:09:46.048*                  | 15:09:46.063      | 15:09:46.146      | 164.155 | 16 / 1            |

#### Redis outage and restoration

| Boundary / attempt | Interruption | Lease expiry | Detection    | Eligible     | DB reservation | Redis enqueue | Horizon reserve / worker entry | Replacement claim | Final publication | Claim s | Outcomes / audits |
| ------------------ | ------------ | ------------ | ------------ | ------------ | -------------- | ------------- | ------------------------------ | ----------------- | ----------------- | ------: | ----------------- |
| Redis outage / 1   | 15:02:09.937 | —            | 15:02:10.258 | 15:03:25.268 | 15:03:31.097   | 15:03:31.138  | 15:03:33.786*                  | 15:03:33.833      | 15:03:33.933      |  83.896 | 27 / 1            |

#### Ten-second exploratory run during host interruption

| Boundary / attempt                           | Interruption | Lease expiry | Detection    | Eligible     | DB reservation | Redis enqueue | Horizon reserve / worker entry | Replacement claim | Final publication | Claim s | Outcomes / audits |
| -------------------------------------------- | ------------ | ------------ | ------------ | ------------ | -------------- | ------------- | ------------------------------ | ----------------- | ----------------- | ------: | ----------------- |
| After claim, first alignment / 1             | 14:59:02.599 | 15:01:02.500 | 15:02:01.497 | 15:02:16.497 | 15:02:21.016   | 15:02:21.046  | 15:02:21.384                   | 15:02:21.440      | 15:02:21.519      | 198.841 | 14 / 1            |
| Inside first page, first alignment / 1       | 14:59:02.658 | 15:01:02.496 | 15:02:01.434 | 15:02:16.431 | 15:02:21.006   | 15:02:21.046  | 15:02:21.529                   | 15:02:21.539      | 15:02:21.585      |  198.88 | 15 / 1            |
| After committed page / 1                     | 14:59:02.693 | 15:01:02.494 | 15:02:01.369 | 15:02:01.366 | 15:02:01.389   | 15:02:01.441  | 15:02:01.477                   | 15:02:01.627      | 15:02:02.037      | 178.935 | 37 / 1            |
| During publication / 1                       | 14:59:02.760 | 15:01:02.502 | 15:02:01.600 | 15:02:01.599 | 15:02:01.624   | 15:02:01.714  | 15:02:02.066                   | 15:02:02.105      | 15:02:02.210      | 179.345 | 21 / 1            |
| Exhaustion run / 1                           | 14:59:03.527 | 15:01:03.474 | 15:02:01.784 | 15:02:16.782 | 15:02:21.056   | 15:02:21.063  | 15:02:21.648*                  | 15:02:21.681      | 15:07:11.895      | 198.155 | 24 / 1            |
| After publication before acknowledgement / 1 | 14:59:03.612 | —            | —            | —            | —              | —             | —                              | —                 | 14:59:03.559      |       — | 23 / 1            |
| After claim, second alignment / 1            | 14:59:07.604 | 15:01:07.527 | 15:02:01.818 | 15:02:16.818 | 15:02:21.076   | 15:02:21.082  | 15:02:21.594                   | 15:02:21.608      | 15:02:21.674      | 194.004 | 17 / 1            |
| Inside first page, second alignment / 1      | 14:59:07.814 | 15:01:07.640 | 15:02:01.879 | 15:02:16.878 | 15:02:21.092   | 15:02:21.107  | 15:02:21.596                   | 15:02:21.618      | 15:02:21.687      | 193.803 | 18 / 1            |
| Later-backoff run / 1                        | 15:00:04.028 | 15:02:03.866 | 15:02:10.865 | 15:02:25.861 | 15:02:31.075   | 15:02:31.100  | 15:02:31.730*                  | 15:02:31.762      | 15:05:11.997      | 147.735 | 19 / 1            |
| Exhaustion run / 2                           | 15:02:21.800 | 15:04:21.668 | 15:04:31.392 | 15:05:01.386 | 15:05:02.146   | 15:05:02.253  | 15:05:02.783*                  | 15:05:02.955      | 15:07:11.895      | 161.155 | 24 / 1            |
| Later-backoff run / 2                        | 15:02:31.916 | 15:04:31.752 | 15:04:41.193 | 15:05:11.188 | 15:05:11.229   | 15:05:11.254  | 15:05:11.811                   | 15:05:11.883      | 15:05:11.997      | 159.967 | 19 / 1            |
| Exhaustion run / 3                           | 15:05:03.147 | 15:07:02.930 | 15:07:10.999 | —            | —              | —             | —                              | —                 | —                 |       — | 0 / 0             |
| Lost delivery / 1                            | 14:59:01.399 | —            | 14:59:01.399 | 15:00:16.408 | 15:00:20.817   | 15:00:20.861  | 15:00:20.873                   | 15:00:20.949      | 15:00:21.067      |   79.55 | 13 / 1            |

#### Fifteen-second exploratory run including the second retry after host wake

| Boundary / attempt    | Interruption | Lease expiry | Detection    | Eligible     | DB reservation | Redis enqueue | Horizon reserve / worker entry | Replacement claim | Final publication | Claim s | Outcomes / audits |
| --------------------- | ------------ | ------------ | ------------ | ------------ | -------------- | ------------- | ------------------------------ | ----------------- | ----------------- | ------: | ----------------- |
| After claim / 1       | 14:59:02.621 | 15:01:02.500 | 15:02:01.362 | 15:02:16.358 | 15:02:31.099   | 15:02:31.127  | 15:02:31.654                   | 15:02:31.761      | 15:02:31.883      |  209.14 | 11 / 1            |
| Inside first page / 1 | 14:59:02.790 | 15:01:02.501 | 15:02:01.437 | 15:02:16.437 | 15:02:31.153   | 15:02:31.163  | 15:02:31.708*                  | 15:02:31.762      | 15:05:32.173      | 208.972 | 16 / 1            |
| Inside first page / 2 | 15:02:31.994 | 15:04:31.740 | 15:04:46.103 | 15:05:16.100 | 15:05:31.479   | 15:05:31.543  | 15:05:32.023*                  | 15:05:32.062      | 15:05:32.173      | 180.068 | 16 / 1            |

## Dispatcher overhead and bounded progress

| Due scan                                | Candidates returned | PostgreSQL plan / execution ms | Shared buffer hits | Access path                                                    |
| --------------------------------------- | ------------------: | ------------------------------ | -----------------: | -------------------------------------------------------------- |
| Idle                                    |                   0 | 1.881 / 0.045                  |                  1 | Partial `normalization_dispatch_due` index                     |
| 105 due heads plus one blocked follower |                 100 | 1.861 / 0.244                  |                 12 | Sequential scans of the small fixture, hash anti join and sort |

Seven empty commands took 28.243–32.352 ms inside the command, including an initial scan of 28.057–32.101 ms with connection and transaction overhead. The PostgreSQL plan excludes PHP startup and network round trips. In the populated fixture, the native background schedule reserved 100 heads in 3.343 s and the remaining five in 0.228 s. Those whole command measurements included the scan, per-head transactions and Redis enqueue. No worker was consuming from that queue, so the same-source follower stayed blocked. A concurrent dispatcher test verified that competing sweeps reserved and delivered a due execution once. A separate PostgreSQL connection held a conflicting table lock in the failed-scan test. The scan returned an error, the next sweep recovered the intact work, and a third sweep found the reservation still in force. Redis restart independently verified recovery of a reservation committed before an enqueue failure.

## Normalization and shared-queue comparison

Each 10,000-row sample used the narrow row-only workload and produced exactly 10,000 outcomes over 313 pages and one publication audit. Active time sums worker slices, and wall time runs from durable admission to publication. Page p95 is the nearest-rank value. RSS is sampled.

| 10,000-row run                                 | Active s | Wall s | Page-write p95 ms | Publication ms | Peak PHP / sampled RSS MiB | Worker query events |
| ---------------------------------------------- | -------: | -----: | ----------------: | -------------: | -------------------------- | ------------------: |
| Approved Phase 3.6, minute sweep               |   14.158 | 15.720 |                33 |             23 | 52.5 / 83.91               |                   — |
| Ten-second sweep with other drills on the host |   17.130 | 19.682 |                65 |             20 | 52.5 / 54.92               |               7,535 |
| Ten-second sweep, standalone repeat            |   13.663 | 15.228 |                36 |             17 | 52.5 / 66.42               |               7,535 |

Two native sweeps ran during the contended sample and one ran during the standalone sample. The contended result was slower than the prior warm observations, which ranged from 13.697–16.506 s active with per-run page p95 of 33–58 ms. The standalone repeat was close to or faster than the approved result on all timing measures at the same PHP peak. Available CPU and OS sampling affect RSS comparisons. The earlier 10,000-row report did not collect worker query events at this scale. A paired 32-row direct delivery on the approved and candidate code in this environment measured 49 query events on each and 62.92 and 62.57 ms client SQL time respectively. That probe isolates the write path. These samples show no material write-path regression and leave the larger capacity matrix open. [Phase 3.6 benchmarks](PHASE-3.6-BENCHMARKS.md)

With two Horizon workers on one queue, concurrent 1,000-row parsing and 1,000-row validation finished along with five 1,000-row normalizations. Four independent source heads spanned three organizations. A same-source follower published after its head. The run produced 5,000 exact normalization outcomes and five audits. Drain from Horizon launch to the terminal check was 7.623 s versus the prior two-worker observation of 8.548 s. The harness prompted the ordinary PostgreSQL dispatcher for the newly unblocked follower, as in the original comparison. This bounded sample checks shared capacity and ordering. The live recovery table measures dispatch on the native cadence.

## Regression and quality

- Focused scheduling, lifecycle and PostgreSQL concurrency and recovery tests passed 16 tests and 196 assertions. The live drills used actual PostgreSQL, Redis and Horizon. A separate live `schedule:interrupt` check stopped the existing minute loop and a new `schedule:run` resumed dispatch.
- The full PostgreSQL regression passed **362 tests and 2,973 assertions**, including published visibility, historical replay and the Phase 4 published input boundary. The one-process run used a test-only 512 MiB allowance and finished in 190.19 s.
- `composer test:bounded` ran the same **362 tests and 2,973 assertions** at 128 MiB. Its four test groups ran 166, 67, 87 and 42 tests.
- Larastan, isolated-candidate Pint, Vue typecheck, Vite build, Blade compilation, English/Arabic translation key and placeholder checks, and `git diff --check` passed.

## Retained findings and release gates

- Retain the accepted-import filter plan at 502.687 ms, deep source preview at 273.933 ms, accepted-history comparison cost on heterogeneous overlap, limited maximum-size cold and warm repeats, and limited hot-key history measurement. The 10,000-row and two-worker samples do not warrant a production capacity estimate.
- Keep production migration sizing, historical currency coverage, SYP denomination exclusion and the irrecoverable source-head policy open. A failed head still requires safe, authorized recovery. Abandonment, skipping and force publication require a separate design.
- Keep inherited upload and HTTP sizing, S3-compatible private storage, cleanup and monitoring, XML resource-access verification, evidence retention, and backup and restoration for release verification. Retain the customer UX backlog. [Phase 3.6 release gates](PHASE-3.6-REVIEW.md#retained-release-gates)
- Persisted capture provenance, background authority, source selection, matching semantics and commit-time eligibility serialization remain Phase 4 design decisions. [Phase 4 input boundary](PHASE-4-INTEGRATION-BOUNDARY.md#decisions-for-phase-4)

## Preservation

The audit used disposable PostgreSQL databases, Redis and private storage. The existing development database, Redis and private evidence paths were outside the audit configuration. The disposable containers, their test volumes, synthetic files and temporary instrumentation were removed. The development services were still running afterward. The combined Git diff for the existing edits in `AGENTS.md`, `app/Providers/HorizonServiceProvider.php` and `bootstrap/providers.php` retained SHA-256 `bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646`.

## Development closure recommendation

Recommend Phase 3 architectural closure for development, subject to approval. The ten-second schedule met the 180-second replacement-claim target in the continuously running drills, including both near-boundary second-backoff samples. The financial authority, ordering and publication checks passed, and the standalone 10,000-row repeat preserved write-path performance. Host suspension and a longer scheduler gap can still exceed the target. Commercial release and Phase 4 implementation await their respective approvals.
