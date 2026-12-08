# Runwire — native worker supervision policy parity

Status: implementation started; hosted qualification pending. Base: main at `2ee26cbbaf1e661ec30824899ebfe823fc8b7c7b` (published 4.1 baseline). Consumer: [Omnibus PR #22](https://github.com/infocyph/Omnibus/pull/22), [Omnibus tracker](https://github.com/infocyph/Omnibus/blob/feature/runwire-worker-supervision/qa/plans/omnibus-runwire-worker-supervision.md). Follow [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), all 13 families and EXEC-01–03.

## Outcome and compatibility

Extend the existing native Supervisor / WorkerGroup / RestartPolicy implementation so an opt-in fixed PHP worker pool can reproduce Omnibus's per-slot consecutive crash budget, linear backoff and clean-recycle reset without one-year windows, string matching or a second supervisor. Preserve current group-wide rolling window, exponential backoff, constructor defaults, named/positional argument compatibility, event/status contracts, HTTP and background workers, reload, autoscaling, readiness, native owned-PID reaping and shutdown. No ProcessRunner migration, new mandatory dependencies, Foundation/Omnibus source changes, automatic merge, tag or release. Proposed additive Runwire 4.2, version subject to final scope and maintainer approval.

## Source-confirmed gaps

- G1: RestartCoordinator::reserveRestart / recentRestartHistory store timestamps by group, not slot; per-slot counts are cumulative telemetry, not consecutive policy accounting. Provide an opt-in per-slot consecutive budget with no time expiration (not a synthetic long window), independent stable slot accounting and bounded state. Keep existing rolling group budget as default. Consider slot-scoped rolling only if it can share implementation without speculative API growth.
- G2: RestartPolicy::backoffForAttempt is bounded exponential. Provide opt-in bounded linear delay (initial * consecutive attempt, saturated at configured maximum), zero-backoff support, monotonic scheduling and overflow-safe arithmetic. Validate derived nanosecond/timer representability; do not allocate from untrusted restart counts.
- G3: Planned recycling bypasses restart scheduling but does not reset a consecutive policy counter. Reset only that slot on confirmed clean planned completion/recycle, after old generation is retired and without a failed replacement falsely resetting the streak. Never reset on readiness alone, crash, startup/warmup failure, forced kill, unknown exit or unrelated slot activity. Decide and document exact replacement/reload/scale-in/scale-out semantics. Preserve cumulative public metrics and default rolling history; distinguish streak from lifetime counters.
- G4: RestartCoordinator::handleExhausted increments a typed reason counter even for a failed replacement that may be recovered without fatal shutdown; SupervisorException has no typed fatal cause. Omnibus currently parses message text. Provide an additive typed fatal exhaustion contract (reason plus group and slot, with existing exception type/message compatibility), not inference from aggregate counters. Distinguish nonfatal reload abort/recycle replacement rejection from fatal pool termination; ensure the original failure survives cleanup.
- G5: ChildExitTransition treats unexpected normal return and externally delivered signals as restart failures unless explicitly planned; Omnibus managed workers already call WorkerContext::requestRecycle after clean completion. Preserve that explicit path, verify opt-in clean completion and stable slot replacement; decide whether a separate opt-in exit classification is necessary for legacy SIGTERM parity. Never classify every SIGTERM as clean or hide crash loops. No extra public API unless a concrete consumer contract requires it.
- G6: Supervisor::run emits SUPERVISOR_STARTING before its try/finally and cleanup operations are sequential; verify listener/startup/cleanup failure isolation, signal restoration, primary exception retention and bounded cleanup. Existing ChildReaper::reapOwned and forceKillAndWait are reusable; verify foreign children remain untouched, no PID reuse hazard, restart cancellation, post-escalation cleanup failure reporting and no unbounded drain. Examine any actual gap before altering code.
- G7: Existing WorkerContext readiness/stop/recycle APIs and parent loop repeat timers are sufficient candidates for Omnibus parent lease polling. Verify prompt stop during idle/backoff, startup/readiness limits and callback failure drain. Add only a minimal supervisor-owned lifecycle hook if existing public APIs cannot provide deterministic cleanup and preserve original exception. Do not count idle polls as requests or introduce misleading child heartbeat guarantees. No queue-specific settlement, DBLayer, cache or broker logic in Runwire.

## Acceptance matrix

| Case | Required outcome |
| --- | --- |
| 4 slots, maxRestarts=5 | Each slot may reserve five consecutive crash restarts independently; sixth in any slot exhausts that slot and follows fatal policy; default group budget unchanged |
| maxRestarts=0 | First unplanned crash exhausts; clean planned recycle remains free |
| Linear initial 0.25s, cap 1.25s | 0.25, 0.50, 0.75, 1.00, 1.25, then 1.25; zero and extreme inputs bounded |
| Crash twice, successful planned recycle, crash | New streak starts at one for that slot only; lifetime counters remain accurate |
| Readiness followed by crash loop | Does not reset crash streak; startup/readiness/warmup failures count appropriately |
| Concurrent slots, replacement failure, reload and scale-in/out | No double reservation, stale generation reset, cross-slot reset, orphan timer or unbounded retired-slot state |
| Fatal vs recoverable budget exhaustion | Typed fatal metadata without parsing text; nonfatal replacement outcomes never masquerade as pool failure |
| Stop during backoff, idle, startup or handler | Cancel pending restarts, cooperative stop where possible, bounded escalation/reap, preserve originating failure |
| Foreign child, missing child, listener failure and partial signal setup | No unrelated child consumption or signaling; restored signal handlers/mask where owned; primary failure and cleanup diagnostics preserved |
| Legacy policy and package | Existing default behavior, public APIs, reload/autoscale, HTTP and background worker tests pass unchanged |

## Ordered tracker

One logical batch = one commit; update tracker in that commit. GitHub-hosted Actions only, ubuntu-latest mandatory QA/analysis/security with PHP 8.4/8.5/8.6 stable/lowest where supported, concurrency cancellation, no duplicate branch/PR runs, 50+ analyzer items per batch when available. Defer performance/bench/endurance only explicitly; correctness, security and real fork/shutdown tests remain mandatory. Record exact revision, workflow/job links, resolved package versions, review threads and actual results. No weakened checks or vendor overrides.

| Batch | Status | Exit evidence |
| --- | --- | --- |
| RW-WP00 | Affected source audited; full caller/hosted evidence pending | Full affected source/caller/test inventory, exact contract and PHPForge rule checklist; baseline existing behavior |
| RW-WP01 | Existing hosted gates retained; baseline tests added; verification pending | Dependency and CI preparation; deterministic tests for current default policy and new acceptance matrix |
| RW-WP02 | Implemented; hosted verification pending | Add typed opt-in restart policy configuration; per-slot consecutive budget independent of telemetry, bounded state |
| RW-WP03 | Implemented; hosted verification pending | Linear bounded backoff with overflow-safe timing; preserve default exponential behavior |
| RW-WP04 | Implemented for clean self-recycle; additional hosted cases pending | Reset consecutive policy on confirmed clean planned retirement; generation/reload/autoscale and exit classification proof |
| RW-WP05 | Implemented; hosted verification pending | Typed fatal restart exhaustion; existing catch/message compatibility and nonfatal distinction |
| RW-WP06 | Implemented; hosted verification pending | Audit and fix confirmed supervisor lifecycle, exception precedence, signal ownership, bounded cleanup and foreign PID issues |
| RW-WP07 | Existing lifecycle APIs retained; regression verification pending | Validate existing readiness/stop/recycle and timer APIs for consumer usage; add only proven missing native primitive |
| RW-WP08 | Expanded regression coverage; hosted verification pending | Hosted real-child and multi-slot regression tests, legacy/default compatibility, reload/autoscale/background/HTTP controls |
| RW-WP09 | Documentation and package scope updated; final audit/CI pending | All applicable PHPForge rules, docs/migration, package exports, mandatory CI and review threads; no performance claim without measurement |
| RW-WP10 | Open | Release-ready review; remove transient tracker only after archiving evidence; published version decision and consumer handoff |

## Engineering evidence checklist (initial)

| Rule family | Boundary / required evidence | Status |
| --- | --- | --- |
| CORE-01/02 | Additive opt-in semantics; smallest correct shared native implementation; no consumer-specific coupling | Pending |
| FLOW | Hosted gates, exact revision, no suppressions, one batch/commit | Pending |
| PERF | No extra polling or avoidable allocation; no throughput claims; qualification separately authorized | Pending |
| COMPAT | Preserve existing constructors/defaults, exception catches, events and PHP matrix | Pending |
| TYPE | Typed policy/failure contracts and finite bounded timing validation | Pending |
| STRUCT | Existing coordinator and transition owners; no duplicate supervisor or speculative interfaces | Pending |
| REQUEST | HTTP/request/coroutine lifecycle unaffected; regression proof | Pending |
| MEM | Bounded per-slot state, timers, retired slot cleanup and no resource leak | Pending |
| SEC | Owned PIDs, safe signal/cleanup, sanitized diagnostics | Pending |
| DATA | No persistence changes; downstream settlement remains consumer-owned; verify no premature termination regressions | Pending |
| OBS | Separate streak from cumulative metrics; accurate typed failure and exit reasons | Pending |
| CONFIG | No mandatory dependency; explicit defaults, package exclusions and docs | Pending |
| OPS-02/04/05/06/11 | Stable bounded concurrency, graceful stop, real child recycle/crash/reap, runtime parity | Pending |
| EXEC-01/02/03 | Expand applicable rule IDs with ruling, behavior, evidence and verified/failed/blocked/pending status during audit; justify N/A | Pending |

## Evidence log

- Planning: inspected main RestartPolicy, RestartCoordinator, ChildExitTransition, Supervisor run/status/reap/exit paths and released WorkerContext, WorkerChildRuntime, SignalBridge, SupervisorStatus and SupervisorException. Omnibus native and managed backends establish the three concrete policy gaps. Existing owned reaping and native stop/recycle are not missing features. Additional lifecycle items are source-confirmed review targets, not all reproduced defects. No implementation or fresh CI claimed.

- RW-WP00/01: affected owners inspected: RestartPolicy, RestartCoordinator, ChildExitTransition, Supervisor, ChildRecord, WorkerGroup, WorkerLifecycleCoordinator, SupervisorAutoscaler, MonotonicTime and existing SupervisorTest/RecycleTest. WorkerGroup caps slots at 1024; keep policy state bounded by slot IDs and separate from cumulative counts. Preserve existing rolling-window accounting, constructor defaults and named arguments. Use additive typed policy options, not a second coordinator. Reset only explicit clean self-recycle of current slot with no overlapping replacement; retain streak across administrative reload/scale transitions to prevent masking replacement failures. Check existing timer representability through MonotonicTime. Current security workflow already disables benchmarks, enables concurrency cancellation and invokes shared PHPForge; no changes needed to Composer runtime dependencies for this batch. Baseline 4c09d85: six observed workflow successes, Security & Standards 48074842608 in progress; no new code verified. Legacy policy unit contract tests added. EXEC-01: CORE-01/COMPAT/TYPE/STRUCT/MEM/OPS applicable; default behavior, state ownership, bounded arithmetic, fail/drain/reap evidence pending. REQUEST/DATA no implementation changes, verify existing HTTP and consumer boundary regression; PERF claims deferred. No N/A blanket exemptions.

- RW-WP02: added RestartBudgetMode with default GROUP_ROLLING and opt-in SLOT_CONSECUTIVE. Reserve per-slot streak without clock or history allocation; keep cumulative counts and current rolling path unchanged. Four real workers each have an independent one-restart budget in regression test. Reset is deliberately the next distinct batch (RW-WP04); no complete parity claim. Hosted results pending.

- RW-WP03: additive RestartBackoffMode enum, default EXPONENTIAL, opt-in LINEAR. Saturate before multiplication for extreme attempts; default arithmetic unchanged. Unit tests cover exact progression, zero delay and extreme finite values. Timer deadline representability remains checked by the existing loop/MonotonicTime at scheduling; audit early validation in RW-WP06. Hosted proof pending.

- RW-WP04: reset the policy streak only when ChildExitTransition reports SPAWN_RECYCLE and PLANNED_RECYCLE for the current PID with no predecessor overlap. Do not reset cumulative counters or administrative reload/scale state; forced/failed/unknown exits do not qualify. Added real-child crash/recycle/crash sequence with maxRestarts=1 and cumulative restart counts [1,2]. Further generation/autoscale and adverse cases remain in RW-WP08. Hosted proof pending.

- RW-WP05: additive nullable readonly exception reason/group/slot, populated only on fatal exhaustion after nonfatal reload/recycle checks. Original constructor and catch type retained. Added real-child readiness/crash exhaustion and legacy constructor tests. Cleanup precedence and nonfatal replacement evidence pending.

- RW-WP05 audit follow-up: hosted Source Audit [48076085078](https://github.com/infocyph/Runwire/actions/runs/48076085078/job/147511350093) failed only the exact 3.1-to-current inventory comparison: three newly changed source types, two added enum types, and one additive RestartPolicy constructor declaration. Enumerated precisely those observed changes with full before/after signatures; no audit workflow relaxation or baseline revision change. Transport-removal gate passed. Rerun pending at new head; mandatory CI not yet green.

- RW-WP05 QA follow-up: f154c1c Source Audit and six other hosted workflows passed. Security & Standards 48076308701 failed six QA lanes on Pint ordered_class_elements and three analysis lanes on Supervisor complexity 81/80. Moved the clean-retirement decision into the existing restart policy owner and sorted its method; no threshold/skip changes. Fresh evidence pending.

- RW-WP06A: record forked PID and readiness stream before watcher/timer registration can fail; cleanup can now see a partially initialized child with zero handle sentinels. Stop requested from STARTING or SPAWNED observers prevents further initial forks. Added starting-stop regression. Existing signal restoration and shutdown deadlines require follow-up; hosted proof pending.

- RW-WP06B: dedicated ShutdownCoordinator owns the existing shutdown-only reap fallback and gives it an absolute monotonic exit bound (maximum configured group grace plus one second, then existing bounded force cleanup). Force-stop shortens that bound. Startup/run exceptions retain first failure, and independent cleanup steps still execute. STARTING stop exits through the same final reporting path. No per-request allocation or additional steady-state polling. New internal type enumerated in exact source inventory. Hosted proof pending; custom-loop cleanup and timing cases remain to be tested.

- RW-WP06C: validate previous handler before replacing it, retain async-mode snapshot even on partial setup, check restore return values and attempt channel cleanup even when restoration fails. Real-child parent callback failure regression asserts exact exception identity, SIGTERM/async restoration, owned PID reap and zero loop handles. SignalBridge source change enumerated; hosted evidence pending.

- RW-WP07: existing parent-loop timer, stop, readiness and explicit recycle APIs cover the consumer contract; no new public heartbeat or cancellation primitive justified. Prevent new restart timers after reentrant stop, retire reaped PID ownership before exit notifications, suppress recycle replacement after an observer requests stop, and never lengthen an existing shutdown deadline. Added backoff cancellation and zero-budget clean recycle/observer-stop regression cases. Hosted proof pending.

- RW-WP06/08 timing follow-up: validate actual maximum reachable restart delay, readiness/shutdown deadlines and rolling-window representability at WorkerGroup construction before forking; slot-consecutive mode does not convert an unused window. Existing pure RestartPolicy arithmetic remains available. Reject previously unusable extreme finite configurations early; use MonotonicTime rather than new conversion code. Regression covers all four duration boundaries. Source inventory updated for WorkerGroup. Hosted proof pending.

- RW-WP08: real-child tests now explicitly cover legacy shared group budget, zero-budget manual replacement rejection retaining the original PID (nonfatal typed reason counter), and unplanned normal return counting as failure rather than free recycle. Existing native foreign-PID, reload, autoscale, network and background-worker suites remain enabled; no additional exit-classification option justified by the explicit requestRecycle contract. Full hosted results still pending.

- RW-WP09 docs: README and native supervision handbook distinguish prefork policies from ProcessRunner, document opt-in constructor and typed exhaustion, streak/reset and nonfatal replacement rules, parent timer ownership, bounded cleanup limits and no queue-specific guarantees. Feature inventory points to new tests. Existing .gitattributes already excludes qa, tests, docs and tools from distribution; no package/dependency edits required. Performance/benchmark qualification remains deferred; no measured RPM claim. Full engineering checklist and exact-head green CI still pending.

- RW-WP09 QA follow-up: 48e12f3 passed seven workflows including Source Audit and Sphinx; Security & Standards 48078970561 failed the mandatory QA/analysis lanes. New RestartPolicy/SupervisorRestartPolicy and existing supervisor suites passed on PHP 8.6 stable, with PublicApiDocumentationTest reporting two missing ShutdownCoordinator method docblocks. Fixed those docblocks, property order and try spacing, consolidated duplicate force/grace stop loop to reduce class complexity, used precise native signal-handler callable signatures, and translated unrepresentable configuration timings to the existing InvalidArgumentException contract with original OverflowException retained. No analyzer thresholds or suppressions changed. Re-run pending. Three bot threads concern signal handler typing and require fresh verification before resolution.

- RW-WP09 analysis follow-up: 01f6d07 Security & Standards [48080752468](https://github.com/infocyph/Runwire/actions/runs/48080752468) passed all six QA lanes and Psalm across PHP 8.4/8.5/8.6. PHPStan alone reports one unique varTag.nativeType finding at SignalBridge line 152, repeated across three lanes, because its native PCNTL handler stub describes callable():mixed while Psalm requires the actual accepted signal callback signatures. Used explicit analyzer-specific type refinements at the native boundary, preserving handler identity and runtime logic. No ignored errors, baselines, thresholds or skipped checks. The previous three analyzer review threads are resolved; new thread 18582 awaits fresh results. Seven other workflows passed; Process Platform Correctness queued. New head qualification pending.

- RW-WP09 analysis follow-up: 56ecbfa [Security & Standards 48082171707](https://github.com/infocyph/Runwire/actions/runs/48082171707) passed all six QA lanes and Psalm; PHPStan reports only assign.propertyType at SignalBridge line 157 across all three PHP versions. Store the opaque native handler as int|callable for PHPStan and retain the explicit Psalm setter signature refinement consistently at acquisition and storage. Remove redundant PHPStan local override; no runtime changes, wrapping, suppression or baseline changes. Review thread 18582 resolved; 18583 pending verification. Seven other workflows passed; Process Platform Correctness remains queued. New head verification pending.

- RW-WP09 analysis follow-up: f7457e2 [Security & Standards 48084028358](https://github.com/infocyph/Runwire/actions/runs/48084028358) passed six QA lanes and all Psalm lanes; all eight independent workflows passed, including Process Platform Correctness. PHPStan still reports one varTag.nativeType error repeated in three lanes because it interprets the Psalm-only getter override. Remove all getter-side refinements and retain the native opaque int|callable storage contract; narrow only at the setter boundary using its registered-handler invariant. Preserve exact handler identity. Add real signal bridge test for original two-argument handler restoration and async mode. No ignored diagnostics or relaxed gates. Latest head verification pending; thread 18582 remains open.
