# Runwire 4.2 — master modernization, native correctness and resource-efficiency plan

Status: **IN PROGRESS — P00 development baseline established; P01–P03 implementation and final qualification open.** Target: 4.2 additive release. Reassess at P00/P01 and before any incompatible public contract change; if a deliberate breaking redesign is necessary, obtain explicit 5.0 decision. No version bump, merge, tag or publication authorized by the planning batch. The implementation PR remains draft until qualified.

Repository: infocyph/Runwire exclusively. Branch: `feature/runwire-4.2` from `main` at `0576e233b99b67489e41258837f5ea01b1c6944d`. Latest observed published release: 4.1.1 (2026-12-08).
Engineering authority: [PHPForge Engineering Principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), reviewed blob `c1f68be02b22a4d3377b7be91f563b12e7f68955`. Recheck current authoritative revision, repository instructions, installed tooling and applicable rulings before implementation and after context recovery.

## 1. Objective and immutable project constraints

Develop Runwire into a comprehensive, exceptionally resource-efficient framework-agnostic PHP process and network runtime: native execution where qualified, hosted execution where the host owns the wire/processes. Feature-rich without bloat; fastest, most secure and most feature-rich are competitive goals, not claims of established superiority. Prove scoped claims through reproducible matched successful workloads, resource evidence, native interoperability and adversarial qualification.

- Correctness, security, integrity, explicit contracts, ownership and operational stability precede throughput (CORE-01). Maximize sustained successful RPM within hard latency/resource/availability budgets; performance first, then safe scalability. At equivalent throughput favor lower CPU, heap/RSS/PSS, native memory, allocations, syscalls, wakeups, connection/descriptor occupancy and maintenance cost. Never trade protocol safety for speed or remove meaningful capability for cosmetic source size.
- **Dependency freeze:** preserve exactly the existing Composer package and platform declarations and constraints in require, require-dev and suggest. Baseline composer.json blob `285e7113c98ed0c94161f7a07b9505fa4a014e25`. Hard requirements php ^8.4, php-64bit ^8.4, ext-filter *. Zero mandatory third-party packages. Preserve existing dev ext-pcntl, ext-phar, ext-posix, ext-tokenizer, PHPForge dev-main@dev, nyholm/psr7 ^1.8.2, psr/http-factory ^1.1, psr/http-message ^2.0, psr/http-server-handler ^1.0, psr/http-server-middleware ^1.0, and all suggestions verbatim. No added/removed/substituted package or constraint changes, no new required or suggested extension, FFI/native shim, vendored third-party library, hidden mandatory executable or external runtime dependency. Prefer entire composer.json unchanged; any policy-only change separately justified/authorized, no weakening. Check declarations in CI; record resolved versions. Comparative packages belong to isolated external benchmark fixtures, not Runwire's Composer graph.
- PHP 8.4 minimum, 64-bit; qualify PHP 8.4/8.5/8.6 and existing platform/host/optional extension matrix. Use supported modern runtime versions and actual capability probes. Explicit unavailable/unsupported results; no pretend portable equivalence, implicit plaintext downgrade, fallback to blocking reactor operations, or unsafe platform workaround. Preserve unaffected 4.x contracts and consumer ranges; no incompatible public removals/default changes/enum additions without checking exhaustive callers and obtaining major-release decision where required.
- **Scope exclusions:** no native HTTP/3/QUIC or WebTransport, no Workerman integration (previously removed), no custom TLS implementation, new mandatory libuv/libev/FFI, transparent global blocking I/O hooks, application router, full HTTP-client framework, reverse proxy/load balancer, ACME, queue/job framework, filesystem storage abstraction, database/cache clients, distributed orchestration, generalized untrusted closure executor, or duplicate promise/concurrency runtime. HTTP/3 at the dedicated edge with H1/H2 upstream is the supported direction. Ordinary UDP is not QUIC. Do not emulate unsupported nested TLS or Windows writable-pipe/tree ownership.
- Keep native portable (single-process), native prefork and host-owned (FPM, FrankenPHP, RoadRunner, Swoole/OpenSwoole) contracts distinct. No competing reactor, listener, fork or lifecycle owner in hosted mode. Native features do not imply host features; verify host-specific capability. Existing Select fallback stays conservative; optimize existing Event backend rather than require new extensions. Respect OS/container hard limits; PHP heap recycle is not RSS enforcement.
- Source budget: preferred 2–2.5 MB or smaller, proposed maximum 3,500,000 bytes of tracked production PHP (decimal MB), including src/ and runtime/ worker code and any production moved elsewhere. Measure package/archive/install and loaded classes, bytecode, OPcache, process tree separately. No source relocation to evade cap, no artificial class splitting, no removing security or tests to shrink. Explicit approval for exceeding cap. Budget is an objective, not a required growth target.
- Consolidate before expanding. One owner and canonical implementation per semantic operation where truly equivalent, preserve distinct native/protocol/host semantics. No new subsystem for aliases, speculative abstraction, hidden full buffering, eager initialization, unbounded queues, unbounded diagnostics or per-request system probing. Use PHP-native facilities, compact state and direct paths; measure algorithm/I/O changes before micro-optimization. Unused capabilities must have no material overhead. Avoid copying, allocations, autoloading and instrumentation on critical paths without weakening boundaries.
- Security continuous: reject ambiguous framing, validate origin/authority and TLS identity, strict outbound destination/credential/tenant policy, bounded protocols/buffers/decompression/IPC, explicit privilege/descriptor and filesystem ownership, request-scope cleanup, redact secrets. Use xxh128/xxh3 only for non-security identity where collision contract permits; SHA3-256 when suitable for cryptographic digests. Preserve existing secure keyed MACs, constant-time verification, entropy and protocol-mandated algorithms (including RFC 6455 handshake SHA-1, not a security hash choice). No weakening taint rules or security checks. Follow SECURITY.md for privately reporting suspected vulnerabilities; do not publish exploit details in public tracker.
- Runwire only. Foundation, Webrick, Omnibus, DBLayer, ArrayKit, CacheLayer, Pathwise, InterMix and other consumers are read-only contract/representative workload references, not implementation targets. No consumer dependency bumps or other repo changes. Preserve existing 4.x compatibility for their current constraints. Record external blockers rather than expanding scope.
- Hosted GitHub Actions only for execution/qualification; ubuntu-latest where supported, real Windows/native/host matrix retained, concurrency cancellation and no duplicate trigger/workload runs. Security/analysis/QA, Source Audit, Portable Native, Release Candidate/package and relevant documentation checks remain active on draft development PRs. At the maintainer's direction, independent H2 reference, real hosted acceptance, Swoole/OpenSwoole and Windows/macOS platform matrices are deferred on draft PRs unless labeled release-qualification; they run on ready-for-review PRs, labeled PRs and manual dispatch (and existing main pushes). These are required release evidence, never inferred green from a skipped job. Run targeted qualification earlier for affected protocol/host/platform changes. Extended matched performance and soak remain opt-in frozen candidate gates; use representative targeted measurements for hot-path changes. No weakening thresholds, adding suppressions to hide issues, inventing green status, or dropping required evidence. Retain existing narrow justified policies and audit them with PHPForge.
- Rolling batches: one coherent batch = one commit including tracker; broad review 50–100 files where meaningful, not artificial padding. Track exact reviewed paths; resolve root cause and continue independent work where feasible, avoid redoing completed audits. No auto-merge, no unapproved release.

## 2. Pinned baseline and inherited work

| Measure | Baseline |
| --- | --- |
| Main | 0576e233b99b67489e41258837f5ea01b1c6944d |
| Latest observed release | 4.1.1 |
| src/ production PHP | 1,650,090 bytes, 385 files |
| runtime/executor-worker.php | 12,952 bytes, 1 file |
| Total production implementation | 1,663,042 bytes, 386 files |
| Total tracked file contents | 4,571,461 bytes |
| HTTP | 436,328 bytes |
| Network | 268,866 bytes |
| Supervisor | 198,849 bytes |
| Runtime/ directory | 182,894 bytes |
| Coroutine | 127,246 bytes |
| Process | 92,067 bytes |
| Loop | 64,912 bytes |
| WebSocket | 62,411 bytes |
| Metrics | 30,397 bytes |
| Executor | 22,208 bytes |
| Other src/ components | 163,912 bytes |
| Composer blob | 285e7113c98ed0c94161f7a07b9505fa4a014e25 |
| PHPForge reviewed blob | c1f68be02b22a4d3377b7be91f563b12e7f68955 |

Comparison source snapshots (not installed size, parity or performance): Revolt EventLoop 93999a4ffca70aaa3890c553001e9f8313a1895c (140,813 bytes); ReactPHP EventLoop bcc0ed9ac093273fa45caa0a8fed8689748c901f (68,951 bytes); Symfony Process ee12df17da905f9996e35a8df06bab2f74178f9b (118,020 bytes); AMPHP core 73c38b323ff8d790abf0f76c56fcc892bda4111a (52,915 bytes). Scope differs: AMPHP splits sync, networking, HTTP, files and parallel into separate packages. Native host runtimes include compiled/Go code; raw source size is not comparable runtime footprint. References: [Revolt](https://github.com/revoltphp/event-loop), [ReactPHP](https://reactphp.org/), [AMPHP](https://amphp.org/), [Symfony Process](https://github.com/symfony/process), [RoadRunner](https://roadrunner.dev/), [FrankenPHP](https://frankenphp.dev/), [OpenSwoole](https://openswoole.com/), native PHP streams/Fibers/proc_open/Event. Use functional and measurement references only; no unreviewed copying or new dependencies.

### Inherited functionality — do not duplicate

- Native H1/H2 TCP/TLS, ALPN, bounded HPACK and flow control, WebSocket over H1, framed TCP/Unix and UDP; native prefork and portable runtime, Event/Select/Swoole loops; host adapters for FPM, FrankenPHP, RoadRunner and Swoole-family. Existing FIXED scheduling default, LATENCY/THROUGHPUT/AUTO opt-in, never lift hard limits with adaptive policy.
- Fiber-based structured tasks/groups/futures/deferred, channel, semaphore, mutex, barrier, task locals, cancellation/deadline ownership, request/worker scope, explicit stream waiting. Existing bound and cleanup contracts must remain intact.
- Happy Eyeballs, worker-backed DNS, bounded coalescing/cache, outbound address/destination/TLS policy, idle and bounded pools, H1 keepalive session, H2 explicit multiplexer, H1/H2 negotiation/dispatcher, experimental ws/wss and HTTP CONNECT/SOCKS5. Reuse these components, not another client/protocol engine.
- ProcessRunner 4.1 (PR #21): cancellation, heartbeat, idle deadline, capture+stream, inherited terminal descriptors, parent-signal opt-in, trusted executable lookup and explicit environment inheritance, bounded output, termination/reaping and known Linux descendant tracking. Preserve Windows and POSIX limitations. Inherited terminal mode is not PTY. No assumption of sandboxing.
- 4.1.1 (PR #22/#23): opt-in per-slot consecutive restart budget and bounded linear backoff, clean recycle resets only slot streak, typed restart exhaustion, bounded shutdown/reaping, cancellation of superseded restarts and validated timing. Preserve default group-wide rolling budget/exponential backoff and cumulative telemetry.
- 4.0.2: observed hosted transport cancellation, Swoole H1 Cookie/status fidelity, RoadRunner StreamStop handshake; cooperative and host-observation dependent, not guaranteed asynchronous disconnect detection. Preserve request ownership and sibling isolation. Do not claim full raw H2 Cookie availability when host consumed fields.
- Existing worker readiness, boot/warmup/ready/handle/reset/drain/shutdown, privilege reduction, lifecycle hooks, autoscaling, control socket, diagnostics and optional GC/recycle. Existing async file and executor bounds, HMAC-authenticated worker IPC, file root policies. Preserve confirmed fixes and exact semantics.

### Source findings / limitations to qualify first

- EVT04/12: LoopFactory has SELECT_CONNECTION_LIMIT=256; this is a conservative connection policy, not a guarantee against high descriptor numbers. Select loop scans sets and has finite deferred/timer budgets. Qualify high-FD handling, fairness, idle wakeups and optional Event at actual concurrency; do not merely increase cap.
- HTC01/02: HttpOutboundDispatcher accepts caller-owned H1/H2 sessions; PooledHttp1Session handles H1, Http2MultiplexConnection is an experimental caller-owned H2 transport, not a general automatic H1/H2 pool. Build one explicit bounded owner over existing verified components. No hidden reuse across origins/tenants, no automatic downgrades, no retry without replayability.
- FS01/02: AsyncFileOperationsInterface defines open() but AsyncFileSystem currently offers short-lived worker-backed read/write/stat/rename/unlink only. Implement worker-owned bounded handles if safe; no native stream resource escapes to reactor, no claims of kernel-native async, general sandbox, durable rename or cross-filesystem atomicity.
- RUN02–06: WorkerRecycleState samples PHP allocator memory, not all process/native/kernel/child resources. SystemResourceProbe detects host/cgroup limits. Reuse it for optional sampled RSS/tree/cgroup data, with explicit availability, measurement semantics and no per-request /proc scanning.
- PRC01–03: ProcessRunner run() is synchronous; existing executor is bounded DNS/filesystem IPC, not general supervised event-loop process API. Reuse command validation/ownership/termination; no second independent process engine or unsafe arbitrary task deserialization.
- Windows 8.4 inherited/null descriptors only; 8.5+ read-only subprocess output readiness, writable piped stdin unavailable; termination direct child only. No Job Object guarantee or shell/taskkill workaround. Linux descendant tracking/POSIX group signaling best effort, not isolation.
- Existing HTTPS-proxy nested TLS (TLS over TLS) unsupported in PHP stream layering; cleartext CONNECT + verified target TLS is distinct. No bypass or plaintext fallback; do not claim support from codec tests.
- Hosted cancellation remains cooperative and transport-observation dependent. Existing experimental outbound protocols require independent peer and exact-head performance qualification before changing labels.
- Existing performance handbook requires frozen exact source, same-runner A/A, five paired 180s runs, 2% sustained successful RPM budget and full 1800s soak. 4.0.2 release notes explicitly did not establish frozen certification success. Latest release-certification history was unavailable during initial review; P00 must obtain actual artifacts, not infer passing from a tag or old docs.

Source references: src/Loop/LoopFactory.php, src/Loop/SelectLoop.php, src/Coroutine/CoroutinePolicy.php, src/Network/BoundedConnectionPool.php, src/Network/CachedDnsResolver.php, src/Http/Client/HttpOutboundDispatcher.php, src/Http/Client/Http2MultiplexConnection.php, src/Runtime/Internal/WorkerRecycleState.php, src/Runtime/Internal/SystemResourceProbe.php, src/Process/ProcessRunner.php, src/Filesystem/AsyncFileSystem.php, src/Filesystem/AsyncFileOperationsInterface.php, runtime/executor-worker.php; docs/architecture.rst, host-compatibility-3.0.rst, upgrade-4.0.rst, process-supervision-4.1.rst, connection-policies-3.0.rst, outbound-handbook-3.0.rst, protocols-3.0.rst, async-file-io-3.0.rst, security-handbook-3.0.rst and performance-qa-handbook-3.0.rst.

## 3. Phase tracker

P00–P18 are phases, not priority P0/P1/P2. P0 confirmed safety/correctness findings block affected work regardless of phase. Establish baseline, audit, consolidation and optimization before substantial expansion; security and resource review continuous. Do not repeat existing capabilities. Every phase pending until exact evidence supports closure.

| Phase | Scope and exit contract | State |
| --- | --- | --- |
| P00 | Pin baseline, dependency/platform/protocol/public contracts, PHPForge checklist, real release artifacts, A/A and resource budgets, version decision | Development baseline complete; remaining release-only resource evidence tracked in P17 and exact-final checks in P16–P18 |
| P01 | Full PHPForge audit of all production PHP files (386 baseline; 388 at c89d3e3) plus relevant tests/config/CI/docs; map real findings and overlaps | In progress; targeted remediation, full inventory and remaining semantic reviews tracked; 4a6e695 CI failures reconciled, candidate recheck pending; d23fe1c all three analysis lanes passed and sampled Pest passed; only Pint empty-body issue reported, correction pending verification; 6084b41 Psalm/Pint/PHPCS and reviewed additive source inventory remediation committed (P01-21); exact-head recheck pending; 67f0dd7 all three analysis lanes and four supporting workflows passed; sampled Pest 1285 passed / one stale timer assertion failed; P10-18 correction committed |
| P02 | Architectural consolidation and code reduction, ownership and public contract audit; equivalent behavior or approved breaks | In progress; shared HTTP/WS framing and ScopeComposition extracted; remaining overlap dispositions open |
| P03 | Resource and execution-path optimization OPT01–35; A/B and matched correctness, no hot-path regression | In progress; focused optimization batches, final measurements pending |
| P04 | Event loops/timers/ready queues/fairness and existing backend capacity (EVT) | In progress; timer/defer registration, heap compaction and repeat deadline overflow retirement; backend qualification pending |
| P05 | Structured concurrency/synchronization/deadline ownership (COR) | In progress; structured composition, terminal cancellation release, bounded synchronization handles and semaphore/mutex/channel/barrier regressions; multi-channel select and full backend profile open |
| P06 | Networking, I/O budgets, DNS/pool/connection ownership (NET) | In progress; connection transfer rollback, DNS caller deadline and exact-once callback settlement, iterative pool grants; broader qualification open; typed transport errors, fork guards and logical dial deadline/cancellation ownership (P06-08–13); late candidate cleanup throwable contract and style corrected (P06-14/15) |
| P07 | Inbound H1/H2 correctness, performance, independent protocol qualification (HTS) | In progress; shared framing, HPACK bounds and control-credit arithmetic; independent peer qualification pending |
| P08 | Outbound H1/H2 session management and streaming/retry/redirect correctness (HTC) | In progress; H1/H2 ownership, replay, GOAWAY, upload accounting, proxy credentials, bodyless framing, extension frames and request target validation; pooling and streaming open; exact HEAD response framing and mixed-case wire regression (P08-10); explicit transient-only retry classification and independent malformed/truncated response tests (P08-11–13a); internal retry tests namespace and close observer remediation (P08-14/15) |
| P09 | WebSocket consolidation, bounded features and interoperability (WS) | In progress; shared framing, centralized close failure ownership, initialization rollback and observer cleanup; peer qualification open |
| P10 | Process supervision/async process handle/executor ownership and platform verification (PRC) | In progress; IPC assignment/FIFO ownership, absolute deadline at allocation/transmission/response and process input bounds; native asynchronous process handles/reaping and platform qualification open; decoded response ownership and drain revalidation (P10-08a/10); normal active cancellation/retirement now uses shared nonblocking terminal-status reap timer, capacity retained through exit (P10-13–17); explicit close/registration failure remain synchronous; paused-worker cancellation regression now waits for reap before stopping |
| P11 | Async file handles and bounded worker-backed operations (FS) | In progress; persistent worker-owned handles, bounded chunk read/write, descriptor copy, byte-preserving paths, native file sync and opt-in same-directory replacement implemented; exact-head/adversarial/performance qualification and crash-stage recovery open; standalone scope shutdown fixtures and formatting corrected (P11-26–30); positive file-session generation validation (P11-31); unique session identity, private descriptor close acknowledgement, healthy worker reuse and fail-closed retirement implemented (P11-32–39); hosted qualification pending |
| P12 | Runtime lifecycle, resource supervision, autoscaling and admission (RUN) | In progress; periodic/auto-scale ownership, allocator accounting and control socket admission rollback; RSS/tree memory, runtime qualification open |
| P13 | Native/host interoperability and faithful capability contracts (HST) | In progress; host normalization, response accounting and analyzer corrections; real host qualification open |
| P14 | Security and independent protocol/adversarial qualification (SEC; continuous) | In progress; ownership and protocol hardening; terminal policy/protocol failures separated from transient transport retry eligibility |
| P15 | Bounded low-overhead diagnostics/metrics (OBS) | In progress; finite snapshot durations, saturating supervisor and local network/error increments; remaining diagnostics evidence open |
| P16 | Full codebase re-audit, source/dependency/contract reconciliation, unsupported modes and exact native/platform/host qualification | Pending |
| P17 | Comparative and frozen sustained performance/resource certification with all required artifacts | Pending |
| P18 | Docs, upgrade guide, examples, release-readiness evidence and human merge/tag approval | In progress; filesystem/coroutine API, ownership, host matrix and explicit replacement durability limits synchronized; final release evidence pending; handle access-mode documentation added; document executor reap and synchronous shutdown boundaries (P18-05); file-session revocation and acknowledgement semantics documented (P18-06) |

## 4. PHPForge and resource optimization tracker

All applicable 13 PHPForge families CORE/FLOW/PERF/COMPAT/TYPE/STRUCT/REQUEST/MEM/SEC/DATA/OBS/CONFIG/OPS and EXEC-01–03 are mandatory. Record rule ID + ruling, affected boundary, required evidence and status (verified/failed/blocked/pending); justify not applicable. Review actual guide before use, especially CORE-01/02, FLOW-02/04, PERF-01–07, TYPE-01, STRUCT-04/05/08/09/10/11/13, REQUEST-01/02, MEM-01/07/09, DATA, OBS, CONFIG and OPS lifecycle rules. Review thresholds trigger investigation, not mechanical type splitting. Use installed PHPForge and current repository tooling first, no weakened checks or parallel redundant audit engines.

| ID | Audit target | State |
| --- | --- | --- |
| OPT01 | Reduce unnecessary objects on connection paths | Pending |
| OPT02 | Reduce per-request allocations | Pending |
| OPT03 | Minimize intermediate HTTP parsing arrays | Pending |
| OPT04 | Minimize string copying and concatenation | Partial: executor offset-based packet writes implemented (P10-01); remaining string paths and profile open |
| OPT05 | Optimize network byte queues | Prior targeted A/B elapsed -34.706%, heap unchanged; drained multi-chunk storage reset and compact owner simplification P03-02/02a; final measurement P17 |
| OPT06 | Optimize bounded read/write buffers | Partial: shared-budget multi-chunk reset and overflow-safe upload allowance/accounting; earlier targeted A/B passed, final qualification P17 |
| OPT07 | Reduce network syscalls | Pending |
| OPT08 | Optimize TCP write batching | Pending |
| OPT09 | Optimize HPACK encoding and decoding | Partial: HPACK table synchronization, never-index and early raw literal bound (P07-02/03); allocation optimization/profile open |
| OPT10 | Reduce timer creation and cancellation cost | Prior repeating-timer churn A/B elapsed -25.140%, heap unchanged; heap compaction and overflow retirement P04-02/03; reprofile and backend qualification pending |
| OPT11 | Optimize watcher registration | Partial: registration rollback across reactor, DNS, connections, scheduler and executor; overhead profile open |
| OPT12 | Reduce Fiber scheduling hops | Pending |
| OPT13 | Optimize ready-queue management | Reviewed bounded FIFO ReadyQueue; existing owner retained; scheduler registration failure/fairness P04/P05 |
| OPT14 | Minimize task-local state copying | Snapshot -31.713% elapsed / -81.50% heap; mixed -21.319% elapsed / +640 B peak heap; tradeoff review open |
| OPT15 | Reduce cancellation callback allocations | Partial: idempotent CancellationWait and completed-future fast path (P05-07/08); allocation profile open |
| OPT16 | Optimize synchronization waiter retention | Reviewed waiter primitives; suspension rollback and barrier recovery implemented; scheduler fault qualification pending |
| OPT17 | Eliminate redundant validation | Canonical response decimal parser in shared and H1/H2 writers; correctness gates retained; workload profile P17 |
| OPT18 | Reduce unnecessary protocol-state transformations | WebSocket header encoding shared; role-specific masking and validation retained; peer qualification P16/P17 |
| OPT19 | Optimize connection pool metadata | Partial: iterative FIFO failure dispatch (P06-03); metadata footprint and contention profile open |
| OPT20 | Minimize DNS worker IPC overhead | Pending |
| OPT21 | Optimize executor serialization | Partial: lossless path transport, aggregate 16 MiB encoded packet cap and bounded queue; IPC serialization profile open |
| OPT22 | Reduce unnecessary process polling | Pending; candidate shared 10ms retire-only timer, pump only on slot release; no idle polling, measurement pending |
| OPT23 | Optimize filesystem worker transfers | Implemented candidate single-job native descriptor copy, persistent descriptors and offset-based IPC; exact-head profiling and qualification pending; candidate healthy process reuse on normal descriptor close; churn/profile measurement pending |
| OPT24 | Reduce supervisor state duplication | Pending |
| OPT25 | Optimize worker startup and warmup | Pending |
| OPT26 | Reduce autoloaded class count | Pending |
| OPT27 | Reduce OPcache production footprint | Baseline bootstrap/lifecycle/coroutine footprint artifacts collected; candidate comparison P17 |
| OPT28 | Minimize tracing and diagnostics overhead | TraceScope and metrics reviewed; supervisor queued-byte aggregation corrected; broader diagnostics overhead pending |
| OPT29 | Optimize GC policy using measured workloads | Pending |
| OPT30 | Audit long-lived references and static state | Partial: idle FIFO, cancellation/observer release and bounded file session lifecycle; full retained-state audit and forced-termination staging recovery open |
| OPT31 | Profile PHP heap, RSS and native memory | Published footprint and RSS baseline captured; targeted heap results recorded; PSS/native measurement P17 |
| OPT32 | Measure total process-tree resource consumption | Published tree RSS 131481600/132358144 bytes; queued-byte supervisor aggregation corrected; full tree/cgroup P17 |
| OPT33 | Optimize idle CPU and wakeup frequency | Pending |
| OPT34 | Measure sustained worker density | Pending |
| OPT35 | Establish workload-specific regression budgets | Existing quantitative acceptance register pinned; broader measured workload budgets required P17 |

Prioritize HTTP/network/connection/protocol, supervisor/runtime and coroutine/loop subsystems. Profile on exact baseline before choosing optimizations; check allocation/data movement, native syscall/buffer cost, callback/queue churn, object retention, kernel/backend pressure and total process tree. Keep disjoint reviewed-path batches. Only merge classes/paths when cohesive and semantically equivalent. Do not add another abstraction for an existing owner.

## 5. Complete candidate inventory

The previous discussion labeled the feature/audit inventory 150, but the enumerated IDs total **154**; every candidate below is retained, plus 35 optimization targets (total 189). These are hypotheses or audit targets, not 154 verified missing features. P0 = safety/correctness; P1 = important practical capability; P2 = selective advanced/feasibility candidate. Audit exact source and current native availability before implementing. Every ID gets a final disposition: implemented, already covered with evidence, consolidated under a canonical ID, satisfied by documented existing/native path, or explicitly approved exclusion/unsupported limitation with rationale. No silent deletion, new dependencies or speculative duplicate engines to satisfy an ID.

### Event loop and scheduler (P04)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| EVT01 | P0 | Event/Select/Swoole reactor architecture consolidation | Pending |
| EVT02 | P1 | Timer-queue allocation and cancellation optimization | Partial: timer conversion profile and executing-timer heap compaction P04-02; churn reprofile pending |
| EVT03 | P0 | Ready-queue churn and compaction audit | Partial: bounded FIFO reviewed and drain admission fixed (P04-01); full churn/compaction qualification open |
| EVT04 | P0 | Descriptor exhaustion and high-FD handling | Pending |
| EVT05 | P0 | Fairness across timers, sockets and deferred callbacks | Pending |
| EVT06 | P1 | Configurable per-tick work budgets | Pending |
| EVT07 | P1 | Event-loop starvation detection | Pending |
| EVT08 | P0 | Monotonic timer precision and overflow audit | Partial: monotonic conversion and repeat-rearm overflow retirement (P04-03); backend precision and fault qualification open |
| EVT09 | P1 | Idle reactor CPU optimization | Pending |
| EVT10 | P0 | Watcher lifecycle and retained-reference audit | Defer, timer and task admission rollback work; remaining backend faults open |
| EVT11 | P1 | Efficient cancellation of inactive watchers | Pending |
| EVT12 | P1 | Existing Event backend capacity qualification | Pending |

### Structured concurrency (P05)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| COR01 | P1 | Bounded concurrent map operations | Implemented scope map; correctness and final profile pending |
| COR02 | P1 | Await-all and await-first primitives | Bounded borrowed-future operations implemented; exact-head QA pending |
| COR03 | P1 | Structured race with loser cancellation | Implemented bounded first-settled callback race; QA pending |
| COR04 | P1 | Deadline and cancellation composition | Partial: nested group cancellation joins and scoped chunk dispatch deadline precheck (P11-09); broader composition qualification open |
| COR05 | P0 | Task-group failure aggregation audit | Partial: failure-check defer fallback and collect-all reverse-completion/spawn-order regression (P05-11); hosted regression verification and fault matrix open |
| COR06 | P0 | Cancellation subscription lifecycle audit | Partial: duplicate/rejected observation rollback, terminal consumer release and retained-state test correction (P05-08/10/10a); backend fault audit open |
| COR07 | P2 | Channel selection across multiple channels | Pending |
| COR08 | P1 | Task-local state inheritance optimization | Copy-on-write implemented and profiled; mixed-inheritance heap tradeoff remains |
| COR09 | P0 | Bounded nested-task ownership | Partial: root admission rollback, nested group cancellation cleanup and closed-channel drain regression (P05-16); broader ownership fault audit open |
| COR10 | P1 | Semaphore and mutex fairness qualification | Partial: bounded primitive handles and FIFO cancellation regressions; six QA lanes passed at 44cb5ce; test callback analysis corrected P05-13a; final backend fairness evidence pending |
| COR11 | P1 | Deadlock diagnostics improvement | Pending |
| COR12 | P0 | Fiber lifecycle and stack-memory profiling | Pending |

### Networking and connection management (P06)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| NET01 | P0 | Connection ownership pipeline consolidation | Partial: attachment and transfer rollback (P01-05a/d); backend cleanup failure matrix open; outbound dial fork ownership and late winner rejection |
| NET02 | P1 | Read/write buffer allocation reduction | Partial: ByteQueue discard accounting profiled; fully drained multi-chunk reset P03-02; remaining read/write paths open |
| NET03 | P1 | Adaptive but bounded I/O chunk sizing | Pending |
| NET04 | P0 | Connection-level and worker-level budget coordination | Partial: shared ByteBudget regression and queued-byte aggregation; global coordination open |
| NET05 | P1 | Pool fairness across isolation keys | FIFO grant failure dispatch made iterative; cross-key stress qualification open |
| NET06 | P0 | Pool exhaustion and stale-socket qualification | Partial: iterative FIFO grants and hard idle expiry at borrow (P06-03/04); stale-socket/exhaustion matrix open |
| NET07 | P0 | Native half-close semantics audit | Pending |
| NET08 | P1 | TLS shutdown and close-notify qualification | Pending |
| NET09 | P1 | TCP keepalive configuration audit | Pending |
| NET10 | P1 | Socket tuning and native capability detection | Pending |
| NET11 | P1 | Datagram overload and packet-loss diagnostics | Pending |
| NET12 | P2 | Inherited listener/socket activation evaluation | Pending |
| NET13 | P2 | Native nonblocking DNS backend evaluation | Pending |
| NET14 | P0 | DNS TTL, cancellation and cache-isolation audit | Partial: admission rollback, exact cancellation reason, finite absolute deadline for success/failure, async DNS callback exactly-once fix (P06-01/02/05/05a/06/07); TTL, negative classification and tenant qualification open; expired and overflowing logical deadline before DNS, original cancellation reason preserved |

### Inbound HTTP/1.1 and HTTP/2 (P07)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| HTS01 | P0 | Shared HTTP validation and response-path consolidation | Partial: canonical decimal validation shared by H1/H2 writers and ResponseSemantics (P02-01a/b); final parity/profile open |
| HTS02 | P1 | Parser allocation and substring-copy optimization | Pending |
| HTS03 | P1 | Streaming body buffer efficiency | Pending |
| HTS04 | P0 | Request-smuggling differential qualification | Pending |
| HTS05 | P0 | Slow-client and slow-upload protection audit | Pending |
| HTS06 | P0 | HTTP/1.1 pipelining fairness audit | Pending |
| HTS07 | P0 | HTTP/2 stream scheduling fairness | Pending |
| HTS08 | P1 | HPACK allocation and decoding optimization | Partial: HPACK table-size and sensitive representation, cursor and literal bounds (P07-02/03); allocation profile pending |
| HTS09 | P1 | HTTP/2 flow-control window tuning | Pending |
| HTS10 | P0 | HTTP/2 control-frame abuse resistance | Partial: P07-05 regression implemented; broader acceptance and CI pending |
| HTS11 | P0 | GOAWAY and graceful drain qualification | Partial: P08-03 regression implemented; broader acceptance and CI pending |
| HTS12 | P1 | Informational response fidelity | Pending |
| HTS13 | P1 | Request/response trailer fidelity audit | Pending |
| HTS14 | P0 | Streaming response backpressure optimization | Pending |
| HTS15 | P1 | TLS and protocol negotiation overhead reduction | Pending |
| HTS16 | P0 | Independent protocol interoperability and fuzz qualification | Pending |

### Outbound HTTP client completeness (P08)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| HTC01 | P1 | Unified automatic H1/H2 session manager | Pending |
| HTC02 | P1 | Automatic bounded HTTP/2 connection pooling | Pending |
| HTC03 | P1 | Shared request/response body streaming contracts | Partial: H1 streaming accounting and bodyless H2 Content-Length validation; full shared streaming contract open; H1 exact HEAD framing regression P08-10 |
| HTC04 | P1 | HTTP/2 request-body streaming completeness | Pending |
| HTC05 | P1 | Unified protocol-aware redirect handling | Pending |
| HTC06 | P0 | Safe retry classification and replayability | Partial: P08-02b case-sensitive replay regression implemented; broader acceptance and CI pending; P08-11–13a explicit transient classification and adversarial wire regressions implemented; successful retry wire qualification, distinct dial/request cancellation propagation and final CI remain open |
| HTC07 | P1 | Retry-After handling within total deadline | Pending |
| HTC08 | P2 | Request/response streaming compression evaluation | Pending |
| HTC09 | P1 | Connection, stream and total timeout separation | Pending |
| HTC10 | P0 | Connection-level and per-stream cancellation | H2 pre-admission and H1 queued deadline rollback implemented; peer qualification pending |
| HTC11 | P0 | Idle connection and GOAWAY retirement | Partial: H1 monotonic idle expiry, GOAWAY refusal settlement and unsent HPACK retirement (P06-04/P08-03/03a/06); independent qualification open |
| HTC12 | P1 | Proxy integration lifecycle consolidation | Pending |
| HTC13 | P0 | Redirect destination and credential isolation | Partial: case-sensitive replay, proxy credential isolation and raw H1 target whitespace rejection; destination differential qualification open; terminal malformed/ambiguous response does not initiate replay, hosted verification pending |
| HTC14 | P1 | Optional PSR interoperability completeness audit | Pending |
| HTC15 | P1 | Request upload backpressure | Partial: overflow-safe H1 read allowance and pre-accumulation upload validation (P08-04/09); full upload backpressure open |
| HTC16 | P0 | Independent real-peer acceptance tests | Pending |

### WebSocket (P09)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| WS01 | P1 | Consolidate client/server frame-processing primitives | Shared wire encoder implemented; independent peer qualification remains |
| WS02 | P1 | Graduate supported outbound paths from experimental status | Pending |
| WS03 | P2 | Bounded permessage-deflate evaluation | Pending |
| WS04 | P2 | HTTP/2 extended CONNECT evaluation | Pending |
| WS05 | P1 | Streaming large-message handling | Pending |
| WS06 | P0 | Fragmentation and UTF-8 boundary audit | Pending |
| WS07 | P1 | Ping/pong timeout and heartbeat efficiency | Pending |
| WS08 | P0 | Backpressure and slow-consumer isolation | Partial: rejected close-frame admission aborts instead of retaining a closing connection (P09-03); sustained slow-peer isolation open |
| WS09 | P0 | Close-handshake and cancellation audit | Partial: close timer/write rejection abort, initialization rollback, terminal observer/heartbeat cleanup and close ownership consolidation (P09-01/03–06a); peer churn qualification open |
| WS10 | P0 | Independent interoperability and churn qualification | Pending |

### Process execution and executor (P10)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| PRC01 | P1 | Event-loop-managed asynchronous process handle | Pending |
| PRC02 | P1 | Coroutine-aware process waiting | Pending |
| PRC03 | P1 | Nonblocking bounded input/output streaming | Partial: existing nonblocking bounded pipe pump, pre-accumulation stdin byte check P10-04; broader streaming and async handle qualification open |
| PRC04 | P0 | Shared process and executor lifecycle consolidation | Partial: IPC assignment and watcher rollback moved to existing IPC owner (P10-02a); process/executor lifecycle integration and nonblocking reaping remain open; response publication shape and deferred drain revalidation P10-08a/10; P10-13/14 centralize subprocess termination and active reap ownership; broader process/executor integration open |
| PRC05 | P1 | Bounded concurrent process admission | Partial: absolute deadline at allocation, pipe transmission and response delivery (P10-02/06/07); native process admission/platform qualification open; post-decode absolute deadline enforcement P10-08 |
| PRC06 | P0 | Process termination and reaping audit | Partial: descendant identity recheck consolidated (P10-05); bounded reaping and platform matrix still open; P10-14–17 nonblocking normal active reap implemented, bounded owned process count, synchronous explicit close remains; OS/platform and latency evidence pending; paused-worker cancellation test now observes asynchronous drain |
| PRC07 | P0 | Linux descendant ownership qualification | Partial: identity-checked descendant signalling and explicit fresh procfs sample after failed signal (P10-05a); independent Linux churn/race qualification open |
| PRC08 | P0 | Process exit-status and signal fidelity | Pending |
| PRC09 | P1 | Heartbeat and idle-timeout overhead audit | Pending |
| PRC10 | P1 | Executor worker reuse optimization | Pending |
| PRC11 | P1 | IPC serialization and copying optimization | Partial: bounded packets, offset writes, idle FIFO compaction, exclusive session affinity and single-job descriptor copy; IPC profile pending |
| PRC12 | P0 | Bounded executor crash recovery | Partial: executor admission rollback and bounded packets; crash recovery matrix open; stale drain notification regression P10-10; P10-15–17 capacity/rollback/stopped-loop and drain regressions added; exceptional registration fallback remains synchronous; close timeout and saturated cleanup fallback regression coverage added |
| PRC13 | P2 | Native PTY support feasibility | Pending |
| PRC14 | P1 | Portable process resource accounting | Pending |

### Filesystem (P11)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| FS01 | P1 | Complete existing asynchronous file-handle interface | Implemented: AsyncFileSystem implements AsyncFileOperationsInterface::open and concrete AsyncFileHandle read/write/stat/close (P11-11–13); hosted API and failure qualification pending |
| FS02 | P1 | Worker-owned persistent file handles | Implemented candidate: one exclusive worker per live handle, unique monotonic session identity independent of subprocess generation, bounded reservation and acknowledged close/reuse (P11-32–39); stale identity, saturation and paused-worker timeout regressions added; hosted churn and platform qualification pending |
| FS03 | P1 | Chunked asynchronous reads and writes | Implemented: path-based sequential readChunks/writeChunks and stable persistent handle read/write; bounded ranges, EOF and partial-failure semantics; exact-head verification pending |
| FS04 | P1 | Streaming file copy and transfer | Implemented: existing socket/file bridge plus single-worker descriptor copy with dev/ino alias refusal, independent offsets and bounded 64 MiB range (P11-20/21); platform/interoperability and performance qualification pending |
| FS05 | P0 | Cancellation and handle cleanup | Partial: queued/pre-transmission/response deadline enforcement, explicit generation close and queued-job cancellation; executor shutdown and best-effort destructor cleanup; active mutation/replace cannot be rolled back; fault/churn and forced stage recovery open; deferred drain revalidation and standalone scope shutdown regression fixtures; active handle retirement now defers normal process reaping; one-worker reservation and graceful descriptor reuse remain open; P11-34–39 idle handle revocation, private-pipe acknowledgement, bounded close deadline and failure retirement; normal healthy reuse implemented candidate; forced stage recovery and full qualification remain open |
| FS06 | P0 | Per-handle and aggregate byte budgets | Implemented bounds: one session per reserved configured worker, one outstanding operation per handle, 1 MiB read/write/replace, 64 MiB copy, existing 16 MiB aggregate encoded packet cap. Resource/churn and sustained profile pending; no aggregate RSS ceiling claim |
| FS07 | P2 | Explicit native flush/fsync semantics | Implemented concrete handle flush and optional native file fsync; worker replacement optional file fsync (P11-11/13/22); supporting-host verification pending; no directory durability claim |
| FS08 | P1 | Opt-in atomic replacement where natively supported | Implemented opt-in <=1 MiB same-directory owner-only staged replacement, regular-file/same-device and stage identity checks, optional file fsync (P11-22/23); supporting-filesystem qualification and forced-termination stage/unknown-outcome recovery open; no crash durability promise |
| FS09 | P0 | Filesystem TOCTOU and special-file audit | Partial: lossless Base64 Unix path/root transport, existing authenticated guard plus pre/post-open regular-file checks, mode enforcement, descriptor identity, alias and symlink checks, stage identity; adversarial tests committed. Concurrent hostile path mutation before open/rename remains unsupported; independent qualification pending |
| FS10 | P1 | Worker assignment and IPC round-trip optimization | Implemented exclusive affinity and bounded FIFO scan, single-job native descriptor copy avoids transferring payload over IPC (P11-12/20); no throughput gain claimed without targeted profile |

### Runtime and worker supervision (P12)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| RUN01 | P0 | Runtime/host lifecycle architecture consolidation | Partial: shared ApplicationLifecycle registration cleanup (P12-01); native/host overlap review open |
| RUN02 | P1 | Optional process RSS-based recycle policy | Pending |
| RUN03 | P1 | Aggregate process-tree memory accounting | Pending |
| RUN04 | P1 | Cgroup-aware capacity and resource pressure | Partial: nested cgroup and process affinity limits; P12-03 complexity remediation verified at 026f5a4; pressure/native qualification open |
| RUN05 | P0 | Descriptor and socket resource budgets | Pending |
| RUN06 | P1 | Memory-aware worker autoscaling | Pending implementation; effective CPU resource probe now also caps by process affinity (P12-02) |
| RUN07 | P0 | Autoscaling hysteresis and stability audit | Partial: missed/blocked/restarted observation pressure reset and idempotent timer start (P12-06/09/10/13); live stability qualification open |
| RUN08 | P1 | Admission and overload feedback optimization | Pending |
| RUN09 | P0 | Graceful reload and generation ownership audit | Partial: blocked and restarted autoscale observations discard stale pressure (P12-10/13); full graceful reload/generation ownership qualification open |
| RUN10 | P0 | Worker crash-loop recovery qualification | Pending |
| RUN11 | P0 | Request-reset and persistent-state isolation | Admitted observer failure cleanup implemented; host-specific qualification remains |
| RUN12 | P0 | Shutdown dependency ordering | Partial: periodic timer ownership and exception contracts through native/background attachment (P12-04a/04b); dependency-order fault matrix open |
| RUN13 | P1 | Optional watchdog and reactor heartbeat | Pending |
| RUN14 | P1 | Worker diagnostics sampling overhead | Pending |
| RUN15 | P0 | Control-socket authorization and lifecycle audit | Partial: control socket admission rollback/retry regression verified by six QA lanes at 44cb5ce; exception annotation corrected P12-12a; authorization/path lifecycle audit remains |
| RUN16 | P1 | Startup and warmup resource optimization | Pending |

### Host-runtime interoperability (P13)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| HST01 | P1 | Unified host capability descriptors | Pending |
| HST02 | P0 | FPM lifecycle and response fidelity | Partial: bounded host input read and positive length proof (P13-02/02a), HTTPS/port metadata and hosted response checks; real FPM fidelity open |
| HST03 | P0 | FrankenPHP worker isolation and cancellation | Pending |
| HST04 | P0 | RoadRunner streaming/backpressure qualification | Partial: RoadRunner final-chunk length validated before accounting and common overflow-safe length checks (P13-04/04a/05); sustained host streaming/backpressure open |
| HST05 | P0 | Swoole/OpenSwoole reactor ownership audit | Partial: Swoole registration rollback and injected periodic timer rejection/retry regression (P12-04/05); real host matrix deferred |
| HST06 | P1 | Hosted disconnect observation improvement | Partial: host HTTPS and socket endpoint normalization (P13-03/08); actual disconnect observation improvement and live qualification open |
| HST07 | P0 | Cross-host header/cookie/trailer fidelity | Partial: RoadRunner case-variant header and empty query fidelity, initialized regression fixture (P13-06/07/07a); cross-host cookie/trailer qualification open |
| HST08 | P1 | Host-native capabilities reuse | Pending |
| HST09 | P0 | Cross-host persistent-worker resource tests | Pending |
| HST10 | P0 | Framework-independent application reset contracts | Partial: shared lifecycle admission/reset cleanup (P12-01/P13-01); hosted qualification open |

### Security and integrity (P14 (continuous))

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| SEC01 | P0 | HTTP parser ambiguity and malformed-input audit | Partial: canonical length parser, outbound target/framing and host input/response length bounds; independent differential fuzz open; transient transport classification separated from unclassified parsing errors |
| SEC02 | P0 | HTTP/2 resource-exhaustion qualification | Partial: HPACK synchronization, cursor/literal bounds, SETTINGS wire widths and control-credit overflow (P07-02–05); independent abuse matrix open |
| SEC03 | P0 | TLS certificate and peer-identity verification audit | Pending |
| SEC04 | P0 | SNI and ALPN negotiation qualification | Pending |
| SEC05 | P1 | Optional client-certificate/mTLS policy audit | Pending |
| SEC06 | P0 | DNS rebinding and SSRF boundary qualification | Pending |
| SEC07 | P0 | Proxy credential isolation | Partial: direct H1 and H2 origin writers reject proxy credentials; proxy lifecycle and independent qualification open |
| SEC08 | P0 | Pool tenant and TLS identity isolation | Pending |
| SEC09 | P0 | Executable, environment and cwd policy audit | Pending |
| SEC10 | P0 | Worker IPC authentication and replay boundaries | Partial: aggregate packet bound and reject lossy JSON input; full authentication/replay audit open |
| SEC11 | P0 | Privilege-reduction and descriptor inheritance audit | Pending |
| SEC12 | P0 | Filesystem authorization boundaries | Partial: existing authenticated worker guard retained, encoded byte paths validated after decode, mode/kind/identity/alias and stage checks plus pinned security regression additions. Four authorized file fingerprints refreshed only; adversarial/taint verification pending; no hostile-dir sandbox claim; unique session identifier, zero closing marker rejected, correlated close acknowledgement required before releasing worker; four existing fingerprint-only fields refreshed after byte verification |
| SEC13 | P0 | Cancellation and cleanup failure isolation | Partial: previous admission rollback plus file session generation retirement, queued cancellation and late-response expiry; full fault/churn matrix and forced stage recovery open |
| SEC14 | P0 | Secret and diagnostic redaction | Partial: sensitive HPACK never-index representation fixed; broader redaction audit open |

### Observability (P15)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| OBS01 | P1 | Near-zero disabled instrumentation overhead | Pending |
| OBS02 | P1 | Bounded runtime latency distributions | Pending |
| OBS03 | P1 | Event-loop lag metrics | Pending |
| OBS04 | P1 | Coroutine scheduling pressure metrics | Pending |
| OBS05 | P1 | Pool wait and connection reuse metrics | Partial: existing bounded pool counters reviewed and grant failure regression; overhead qualification open |
| OBS06 | P1 | Protocol-specific backpressure diagnostics | Partial: queued-byte pressure aggregation and saturating network/pressure increments (P15-03); protocol pressure qualification open |
| OBS07 | P1 | Process and worker resource metrics | Partial: normalized allocator peak/current and saturating completed-request accounting (P12-11); RSS/PSS/tree measurement and explicit availability remain open |
| OBS08 | P0 | Error and cancellation classification consolidation | Partial: DNS owner cancellation reason and saturating error/request failure accounting (P15-04); classification audit open |
| OBS09 | P2 | OpenTelemetry semantic alignment | Pending |
| OBS10 | P0 | Bounded diagnostic cardinality and export cost | Partial: finite decoded durations, bounded supervisor aggregation and worker-local network/error counter saturation (P15-03/04); export-cost qualification open |

## 6. Domain-specific acceptance contracts

### Reactor and structured concurrency

- Preserve one owner per loop/watcher/timer, cancel exactly once, retire closed/stale registrations and callbacks, ensure no delivery to recycled descriptor owners. Monotonic deadline and timer overflow checks at boundary; no unbounded deferred/timer/ready work or tombstones; fairness across I/O, timers and tasks, no busy polling idle reactor. Native Event/Select/Swoole shared behavior only where supported; qualify actual descriptor limits and high-FD failure. Optional budgets never disable hard limits; no global reactor takeover on hosted runtime.
- Fiber scheduler remains single coherent concurrency architecture. Bounded tasks, nested ownership, waiter queues, cancellation subscriptions, task locals, ready backlog and resumes per tick. New map/all/first/race/selection primitives must compose existing scope/future primitives with bounded admission, explicit result/failure ordering and loser cancellation/cleanup; scope cannot report completion while owned work is live. Distinguish cooperative cancellation from preemption; arbitrary blocking PHP APIs remain blocking. No unbounded failure aggregation or retention of completed fibers. Test cancellation before/during/after registration, reentrancy, deadlines, cross-scope ownership, deadlock diagnostics, fairness and resource cleanup. No implicit detached jobs.

### Networking and native protocols

- Preserve physical socket ownership, isolation key, actual peer verification, DNS/TLS and connection lifecycle; bounded per-connection and aggregate memory/queue/active/pending limits, deadline-aware permits, truthful write result/partial progress, slow consumers, half-close and graceful drain only for qualified transport. Pool lease and socket reuse require fully drained, quiescent, verified connection, no callback/foreign-state retention. No cross-tenant, certificate, proxy or protocol pooling. DNS cache/coalescing bounded by TTL/capacity and individual caller deadlines; revalidate address policies on every actual destination, not trust DNS alone. No hand-written general DNS protocol merely to avoid executor, no new native backend dependency. Inherited sockets/socket activation only where verified ownership, identity, permission and lifecycle possible with existing PHP/host capabilities.
- One authoritative validation for common H1/H2 request/response semantics; preserve protocol-specific states and strict framing, header authority, lengths, trailers, connection semantics, informational/final statuses and terminal transitions. Validate with independent protocol peers and negative/differential/fuzz tests in authorized CI fixtures. Maintain bounded request header/body/frame/stream/HPACK state, control-frame budgets, queue and stream/connection flow control, fair scheduling, reset/GOAWAY/drain and cancellation cleanup. Never accept ambiguous framing or trade strict parsing for throughput. HTTP/1.1 and HTTP/2 only; no HTTP/3/QUIC revival. Preserve existing FIXED default; any adaptive profile must pass steady-state/transition/fairness/tail-latency evidence without raising hard limits. Informational/trailer feature capability must distinguish native/host limitations.
- Shared buffer/byte-queue and writer optimization must preserve partial writes, ordering, backpressure and byte accounting. Test slow peers, timeouts, disconnect, connection reuse, cancellation, stalled siblings, large body/stream windows, malformed inputs and mixed protocol churn. Do not claim zero-copy or kernel-native async unless actually demonstrated. Native OpenSSL chain/peer-name/SNI/ALPN validation and optional mTLS; never downgrade on failure. TLS close-notify and encrypted half-close qualified independently, not inferred from cleartext relay.

### Outbound client and WebSocket

- HTC01/02 are one bounded session owner over existing verified H1 pool, H2 multiplexer, dialer, dispatcher, DNS and protocol negotiation. Explicit isolation-key dimensions, per-origin/per-tenant/global capacity, fair waiters, connection/stream budgets, TLS peer identity, idle expiry, drain/GOAWAY and session retirement. H2 admission honors peer SETTINGS and native stream limits. No unverified cross-origin H2 coalescing, hidden cookie jar, or automatic protocol downgrade. Explicit caller-owned sessions retained for compatible 4.x.
- Shared body streaming and response contracts avoid materializing large data; cancellation/timeout budgets compose with request ownership, short-circuit/close on invalid framing. Retries only for positively safe replayable operations, with bounded attempts/delay and total deadline; unknown/partially accepted writes and visible responses never blindly replayed. Retry-After must respect configured limits. Redirect destination authorized and identity rechecked, cross-origin credentials and private headers isolated, proxy authentication never forwarded to origin. No nested TLS emulation: qualify only supported proxy topology. Request upload and response backpressure and H2 stream isolation under concurrency tested on independent peers. Preserve optional PSR bridging without mandatory PSR runtime package.
- Reuse existing RFC 6455 frame/session machinery, role-specific masking, validated upgrade, origin policy, UTF-8/fragmentation/control/close semantics. Qualify supported outbound experimental modes before stable status. Streaming large messages explicit bounded buffers with whole-message validity and failure semantics; no implicit unlimited accumulation. permessage-deflate and H2 extended CONNECT are P2 feasibility, not default requirements: only with proven native existing capabilities, strict negotiation, bounded decompression/work/state and independent interoperability. No WebTransport. Do not bypass required browser origin/auth boundary. Test cancellation, ping/pong, slow consumer, fragmented input, close and churn; retain protocol-mandated handshake semantics.

### Process execution, executor and filesystem

- Preserve validated argv shell bypass, explicit executable/env/cwd grants, input/output/deadline/heartbeat/idle bounds, first terminal cause, exit-status and signal fidelity, deterministic pipe cleanup and reaping. Proposed async process handle uses existing validated setup and lifecycle engine; no blocking proc_close/reap or busy polling on reactor path. Prove platform support, bounded concurrency and separate capture/stream limits, exactly-once completion under cancel/timeouts/exceptions and graceful termination/drain. Linux descendant/POSIX group handling best effort; no sandbox or Windows process-tree guarantee. PTY feasibility only if safe existing native mechanism available, inherited I/O remains explicit non-PTY. Windows writable pipes/8.4 capture unsupported as documented; no shell/taskkill/FFI workaround. If async handle cannot be safe on a platform, reject that capability.
- Executor remains bounded allowlisted operational worker IPC with authenticated messages, correct request/job IDs, payload length/work limits, finite pending queue, ownership, crash recovery and cancellation. Do not add arbitrary serialized closure execution or queue framework. General trusted parallel-task feasibility only for explicit allowlisted operations under existing executor constraints; no new generic task engine. Never replay uncertain side effects after worker loss. Verify worker reuse, crash, malformed IPC, timeout, cancellation and parent/child retirement; protect secrets and preserve existing security policy.
- AsyncFileOperationsInterface completion must use worker-owned opaque handles bound to process, worker generation, scope and access mode. No native stream crossing process boundary; bounded handle count, queued operations, read/write chunks, total bytes, cursor semantics and close on scope/worker loss. Explicit partial-write/error/EOF results, backpressure and cancellation; no hidden synchronous reactor file calls. File copy uses bounded streaming and source/destination ownership. Preserve root/symlink/special-file validation; acknowledge concurrent hostile filesystem mutation TOCTOU limitations; no sandbox claim. Flush vs fsync vs atomic name replacement vs crash durability distinct; same-filesystem authorized replacement only if native semantics and failure cleanup verified, no copy/delete fallback pretending atomic, no unproven durable promise. No Pathwise storage layer.

### Native runtime, worker resources and hosted contracts

- One application lifecycle owner, boot/warmup/readiness only after process/privilege identity and concrete runtime capability established. Post-fork ownership of sockets, IPC, metrics and application state; request reset even on failure/cancel/deadline. Preserve FPM request-scoped model; host-owned reactors/listeners/pools not controlled twice. Worker shutdown order explicit, bounded drain/forced stop and primary failure preserved; no orphaned request tasks, handles or callbacks. Keep 4.1.1 per-slot restart behavior, clean recycle reset, typed exhaustion and superseded-restart cancellation.
- Optional RSS/tree/cgroup resource telemetry sampled on bounded cadence, portable unsupported/unknown states distinct from zero, distinguish PHP allocator memory vs RSS/PSS vs cgroup total; account child processes/shared memory without naive RSS summation claims, no per-request procfs I/O. OS/container limits hard enforcement, Runwire recycle policy best-effort. Memory/FD/socket/admission budgets based on measured peak and workload pressure, reserve headroom, validate units/overflow. Autoscaling hysteresis, dwell, warmup/ready and bounded scale-in, never increase hard admission limits dynamically; qualify under surge, slow start, crash loops, resource saturation, reload and shutdown. Control socket private authorization, bounded payload and command ownership. No external orchestration or root-by-default policy.
- Cross-host capability descriptors and actual native tests: FPM, FrankenPHP classic/worker modes as supported, RoadRunner worker/streaming handshake, Swoole/OpenSwoole reactor/coroutines, native portable and prefork. Verify header/status/raw cookie/trailer fidelity only where host exposes it; never reconstruct consumed raw wire metadata as proof. Observed transport close cancels bound request only, siblings unaffected; no guarantee during unrelated blocking work. Preserve host-owned shutdown and request reset, fail explicitly on incompatible options. Test actual hosts rather than only dynamic mocks.

### Security, observability and cross-domain qualification

- Keep centralized trust-boundary validation and cancellation/ownership semantics, retain necessary defensive checks at real boundaries. Use authorized independent peers, fuzzers and bounded adversarial fixtures to verify protocol limits, destination authorization, SSRF/rebinding protection, TLS/mTLS policy, credential/tenant isolation, IPC authentication, filesystem and executable policy, privilege/descriptor handling and cleanup. Never publish exploit details or private advisory material in plan/PR; route confirmed vulnerabilities via SECURITY.md. No speculative claim of complete security or universal sandbox.
- Observability optional/bounded, preserve current public defaults in additive release. Avoid clocks/formatting/allocations on disabled path where contract allows. Bounded labels, latency buckets, counters, process resources and export volume, no secrets or request bodies by default. Correct classification of cancellation/deadlines/transport/protocol/app errors, unknown vs zero, success only for complete valid operations. No new telemetry package or monitoring server. Reuse existing diagnostics, tracing and metrics.

## 7. Performance, resource and release gates

Use existing release-certification, release-candidate, PHPBench, comparative/independent-peer, syscall, mixed native lifecycle, scheduler pressure, adaptive and host evidence tooling rather than create another framework. Match correct behavior, PHP/native extension versions, transport/TLS, host runtime versions, CPU/RAM/affinity, network, topology, workers/concurrency, keepalive, payload, workload, warmup, OPcache/JIT, security limits and dependency resolution. Compare current pinned main and published 4.1.1; record exact historical comparator separately and do not silently move regression baseline. Raw native primitives and other runtimes are reference workloads, not mandatory dependencies. Install comparator packages in isolated CI projects only.

| Workload | Required evidence / reference |
| --- | --- |
| Cold bootstrap and first use | Wall/CPU, heap/RSS/PSS, loaded files/classes, OPcache shared footprint; host adapter with/without Runwire |
| Reactor idle and busy | Event/Select/Swoole, native Event/Revolt/ReactPHP reference; wakeups, idle CPU, timer/watcher churn, lag/fairness, high descriptors |
| Coroutine and synchronization | Native Fibers/AMPHP/AMPHP Sync; tasks/sec, memory/stack, ready/waiter counts, cancellation and fairness |
| H1 and H2 small and mixed responses | Matched native/AMPHP/ReactPHP/OpenSwoole/FrankenPHP workloads, successful RPM, tail latency, resource cost, protocol fidelity |
| TLS and streaming | Handshake cost, bytes/syscalls, throughput, backpressure, memory, slow peers, flow-control fairness, cancellation/cleanup |
| Outbound DNS/dial/TLS/pool/H1/H2 | Native and AMPHP HTTP Client; fresh dial vs true pool hit, multiplex, stream churn, failures and isolation, reuse/retirement and resource cost |
| WebSocket | Independent peers and AMPHP/OpenSwoole matched workloads; message rate/size, fragmentation, slow consumer, heartbeat, churn and close |
| Process/executor | Native proc_open/Symfony Process/AMPHP Parallel where semantics match; startup, CPU, pipes/IPC, throughput, cancellation, reaping and tree ownership |
| Async filesystem | Native blocking reference/AMPHP File, worker-backed cost, reactor responsiveness, bounded handles/bytes, failures and cleanup |
| Native workers/supervisor | Startup/warmup, crash/recycle/reload, readiness, stable scale-in/out, resource pressure, total worker/child tree, no stale processes |
| Real hosted runtime | FPM, FrankenPHP, RoadRunner, Swoole/OpenSwoole actual supported versions; fidelity, lifecycle, reset, cancellation, host overhead |
| Mixed sustained and failure soak | Exact-source valid responses, p50/p95/p99, CPU/success, heap/RSS/PSS, total tree/cgroup, descriptors, queue/backpressure, errors, fairness and resource return after drain |

- PHPForge PERF-01–07 authoritative. Existing frozen release methodology: same-runner A/A both directions before A/B; five paired 180-second trials for applicable certification workloads; maximum 2% median sustained successful-throughput regression on stable critical workloads, target variance <=2.5% where feasible, full 1,800-second resource soak (not replaced by smoke). Preserve any stricter existing workflow conditions. Control CPU affinity, load generation saturation, warmup and shared-runner interference. Inconclusive/noisy measurement is pending; rerun/control, never relax threshold to pass. Record exact frozen SHA, samples, artifacts, commands, environment, success/error/latency and resource distributions. No comparing unmatched protocol/feature/safety behavior; count only complete verified responses. A/A and A/B should exercise mixed/native/host workloads where applicable, not only a trivial hello-world microbenchmark.
- P00 establishes the published measured A/A baseline, immutable identity and acceptance policies. At the maintainer's direction, complete broader measured CPU, memory, PSS/RSS, native memory, connection/FD/queue, syscall, network bytes, backpressure, idle wakeup, latency and success budgets in P17 on the frozen revision; preserve or improve baseline wherever feasible. No unbounded retention, leaks or busy loops, no memory-limit increases to hide failures, no offloading work to hidden executor children without counting their cost. Measure total tree and cgroup separately; shared RSS double counting explicitly handled. Resource capacity/density measured under fixed limits and representative workloads. Tradeoffs require explicit bounded rationale and approval.
- Required CI includes security-standards, source-audit, documentation, portable-native, process-platform, HTTP/2 independent-reference, real-host-acceptance, swoole-coroutine, release-candidate and release-certification as applicable. Use existing PHP 8.4/8.5/8.6 coverage and actual supported platform/extension combinations; qualify Windows limitations and portable single-process mode explicitly. No weakening or bypassing existing independent-reference or safety gates. No claim a test on one host/version certifies all. Track missing real-host/extension binary evidence as blocker, do not invent parity. Qualification includes TLS/H1/H2/WS independent peer, cancellation/fault, malformed-input and resource stress, worker supervision, IPC/filesystem, host reset and native acceptance. Preserve existing public API/migration ledgers and revise deliberately where authorized.
- Source/dependency freeze and all required exact-final-head tests, static/taint/security, resource and performance qualification plus docs and explicit unsupported matrix required before release readiness. Prior tags, green old workflows or short smokes cannot certify a changed candidate. Document bounded limitations and fair competitor comparisons. No universal fastest/most secure claim without evidence.

## 8. Execution tracker and evidence register

One coherent batch per commit; tracker updated alongside code/tests/docs. EXEC-01: identify actual source paths, scope, contracts, callers, rule rulings and evidence before implementation. EXEC-02: revise checklist with findings, preserve open items during context recovery; review automated edits and detector changes. EXEC-03: check final diff, affected callers, exact revision, commands/results and blocking/failed/pending status; do not claim completion with required tests outstanding. Continue independent batches where feasible; no repeated reviews without new reason. Record canonical ownership for overlapping IDs (connection/cancellation, native process lifecycle, protocol validation, worker resource accounting, metrics/error classification); verify each affected contract.

| Batch | Scope / reviewed paths | Rule / boundary | Required evidence | State | Commit / CI |
| --- | --- | --- | --- | --- | --- |
| PLAN-01 | Pinned main, master plan, full candidate inventory | EXEC-01/03, CORE, CONFIG | Branch ancestry, read-back, only plan added, Composer unchanged | Plan recorded; verify after write; no runtime claim | Planning commit |
| P00-01 | Baseline, public contract/version, exact release evidence and resource budgets | PERF-01–07, MEM, OPS, COMPAT, CONFIG | Baseline CI/artifacts, A/A, current dependency/native matrix, explicit budgets | Development baseline complete; broader P17 measurements and final-head verification still mandatory | 49259409303; evidence below |
| P01-01 onward | Cohesive full-source audit batches | All applicable 13 families | Reviewed path inventory, per-ID findings and evidence, exact-head checks | In progress; targeted semantic review and remediation, full semantic inventory not complete | Batch history below |

Maintain stable IDs and per-ID dispositions, rule checklist, phase status, reviewed-file register, canonical implementation batches, source/loaded-code/resource deltas, native/host/OS support matrix, explicit breaks/upgrade decisions, commit/CI links and unresolved blockers. Reconcile all 154 candidates and 35 OPT before final readiness; no silent dropping. Preserve tracker until implementation and qualification complete and explicit cleanup authorization; Git history retains evidence.

### Current status snapshot (supersedes historical batch notes)

Observed implementation candidate [61ad555](https://github.com/infocyph/Runwire/commit/61ad55509bb0eef0c4186ea38213621c6b413675), 235 PR commits before tracker reconciliation; 390 production PHP files / 1,732,995 bytes. Ten new commits since [67f0dd7](https://github.com/infocyph/Runwire/commit/67f0dd734d7c2d616cf9560373d6948bf64bfd1f). Exact predecessor [Security & Standards](https://github.com/infocyph/Runwire/actions/runs/49314667174): all three analysis lanes and clean install passed; all six QA lanes failed overall, sampled PHP 8.5 stable Pest 1285 passed and one failed (40726 assertions), paused-worker cancellation test stopped before the reap timer was dispatched and expected zero timers. P10-18 updates stop boundary to drain without removing cancellation, callback or cleanup assertions. Source Audit, Release Candidate, Portable Native and Documentation passed on predecessor; four draft-deferred workflows skipped. P11-32–39 separates unique logical session identity from subprocess generation, revokes handle immediately, admits private authenticated file_close command within existing job/packet bounds with two-second deadline, reserves worker until correlated true response with closing reservation, then makes healthy worker available. Responses are correlated on private pipes, not independently MAC-authenticated. Active or queued session work at close, saturated cleanup admission, invalid acknowledgement and close timeout retire the worker rather than reusing an uncertain descriptor. Added reuse/stale-token, saturation and paused-worker timeout regressions; no completed hosted verification yet. Manifest independently checked byte-for-byte identical except exactly four already-authorized executor-worker fingerprint fields (b1e3e3ce556fe1437540a4deb16b4dddcb874635c045a91c461e33646c0289e7 -> c00f7ad299da2c85cd702f946225268cb08f5a97d021976bd13c94f414402b8b); no dependency or sanitizer-scope changes. Candidate [Security & Standards](https://github.com/infocyph/Runwire/actions/runs/49320012815) queued, Source Audit pending, Portable Native and Release Candidate queued, Documentation pending, Process Platform in progress at inspection. No claim of green CI or throughput gains. Cleanup jobs use normal admission/statistics; explicit close can still wait for worker exit, one concurrent descriptor per reserved process, forced-stage recovery and full process-tree/host qualification remain open.

Observed implementation candidate [c195935](https://github.com/infocyph/Runwire/commit/c195935608c2164136a7faab6e0125cbfdb5fe29), 224 PR commits before this reconciliation; 390 production PHP files / 1,730,154 bytes. Eleven new source, regression, docs and reviewed inventory commits since [6084b41](https://github.com/infocyph/Runwire/commit/6084b412a379ef4c2b6c95492889c3ba95723d84). Exact predecessor [Security & Standards](https://github.com/infocyph/Runwire/actions/runs/49312337253): three analysis lanes failed (sampled PHP 8.4 PHPStan passed, Psalm six diagnostics: five internal-class test namespace and one missing throws); all six QA lanes failed overall (sampled PHP 8.4 stable Pint two blank-line issues and PHPCS one unused observer parameter, no Pest failure reported). [Source Audit](https://github.com/infocyph/Runwire/actions/runs/49312336025) reported three changed network types and one added internal type, zero unexpected declaration changes/removals. Exact listed inventory deltas reviewed and recorded without altering baseline or gate predicates. Release Candidate, Portable Native and Documentation passed on predecessor; four draft-deferred lanes skipped. Active executor cancellation/retirement now closes pipe ownership and signals the worker, retaining a capacity slot until a shared 10ms timer observes exit and reaps; the normal dispatch path no longer waits in proc_close for a running child. Explicit close and registration-failure rollback intentionally remain synchronous, including stopped-loop shutdown; uninterruptible OS children can still delay shutdown and retain slots. Reaper timer reschedules only while retiring children exist and pumps only after released capacity. Regressions cover active cancellation, replacement admission, drain ordering and stopped-loop cleanup; hosted verification pending. No worker protocol changes, no dependency or composer manifest edits. Candidate [Security & Standards](https://github.com/infocyph/Runwire/actions/runs/49314496425) queued, Source Audit, Portable Native and Release Candidate in progress, Documentation cancelled, four deferred lanes skipped. Do not infer green or release readiness. Graceful descriptor close/healthy worker reuse, staging recovery, full asynchronous explicit shutdown, request/dial cancellation composition, process-tree accounting, native process platform matrix and independent/performance certification remain open.

Observed implementation candidate [7864790](https://github.com/infocyph/Runwire/commit/786479050ad3c4d48864a8f23990b29a52322d77), 212 PR commits before this reconciliation; 390 production PHP files / 1,727,866 bytes. Eleven new commits since [d23fe1c](https://github.com/infocyph/Runwire/commit/d23fe1c686e51fac627ddfa9e7898fcfa29bc5ff). Exact predecessor [Security & Standards](https://github.com/infocyph/Runwire/actions/runs/49309532521): three analysis lanes passed; six QA lanes failed overall; sampled PHP 8.6 prefer-lowest log confirms Pest and remaining QA checks passed except one Pint single_line_empty_body finding in AsyncFileHandle. Source Audit, Portable Native, Documentation and Release Candidate passed; four draft-deferred workflows skipped. P11-31 enforces a positive generation instead of an empty constructor. New internal transient network exception establishes a security-relevant classification boundary (known socket errors, empty pre-head EOF, peer/read/write closure); plain RuntimeException, TLS policy/verification, protocol and cancellation failures no longer qualify for automatic replay. This intentionally tightens public shouldRetry behavior without changing its signature. Numeric fork admission, logical cancellation reason, expired/overflow budget settlement, monotonic child deadline and late winner rejection implemented with targeted regressions (fork/late handoff and successful retry integration remain unverified). Composer is byte-for-byte unchanged from d23fe1c. Current exact candidate [Security & Standards](https://github.com/infocyph/Runwire/actions/runs/49312214532) in progress, Source Audit and Portable Native pending, Release Candidate and Documentation queued, four deferred workflows skipped. Do not infer green CI or complete P06/P08. Nonblocking subprocess reaping, healthy file-worker reuse, forced-kill staging recovery, full request/dial cancellation composition, source-wide audit and independent/performance qualification remain open.

Observed candidate [4274297](https://github.com/infocyph/Runwire/commit/4274297bf0d29385bae6192014449ea9eb2b6ca1), 200 PR commits before this tracker-only reconciliation; 389 production PHP files / 1,725,016 bytes. All four previously interrupted batches P11-24/P10-08/P11-25/P10-09 are present. Twelve additional source/test/docs/style batches completed since [4a6e695](https://github.com/infocyph/Runwire/commit/4a6e6957a4bf2169f11c44d18d2f638c06a4c6f9). Exact [4a6e695 Security & Standards](https://github.com/infocyph/Runwire/actions/runs/49304467153): three analysis lanes failed on one worker-record array-shape finding (previous complexity findings absent); six QA lanes failed with two observed Pest test failures, 900-second test timeout and six Pint issues. Clean install, Source Audit, Documentation, Portable Native and Release Candidate passed on that predecessor; four draft-deferred independent/platform/host workflows skipped. Fix candidates: complete worker record, revalidate deferred drain notifications, close borrowed executor on standalone test scope shutdown, document handle mode, apply targeted Pint order/spacing and exact HEAD semantics regression. The QA timeout prevented final Pest assertion diagnostics; identified causes are source-supported hypotheses until fresh CI. The exact candidate had no pull-request workflow records returned at inspection; no green claim. All require/require-dev/suggest declarations equal pinned main; exactly four existing worker fingerprints refreshed for whitespace-only worker change. Nonblocking reaping, normal descriptor close/reuse, safe retry classification, forced-kill staging recovery and independent/performance qualification remain open.

Historical snapshots:

Observed candidate [173b7e9](https://github.com/infocyph/Runwire/commit/173b7e9f3520d7fc5b37f0758cfdfd7c52302e54), 167 PR commits. Portable Native, Release Candidate and Documentation passed; [Source Audit](https://github.com/infocyph/Runwire/actions/runs/49297551495) failed on two changed constant declaration expressions in ScopedFileTransfer; no other unexpected deltas. [Security & Standards](https://github.com/infocyph/Runwire/actions/runs/49297552167): three analysis lanes and clean install passed, six QA lanes running at inspection. User authorized narrowly scoped worker sanitizer fingerprint refresh only; all require/require-dev/suggest and other policy fields remain frozen. Plan: reviewed worker protocol, exclusive affinity, bounded handle access and lifecycle, regression qualification. No blanket taint escape changes.

Implementation predecessor [1707d4a](https://github.com/infocyph/Runwire/commit/1707d4af5b8719b6a50f7f9af88526caf9e75d6f), 183 PR commits; 389 production PHP files / 1,724,264 bytes. Sixteen remediation/implementation/regression/docs batches since 173b7e9. The user-approved worker-fingerprint exception removes the former FS01/02 policy blocker. Composer is byte-for-byte identical to 173b7e9 except exactly four occurrences of the executor-worker SHA-256 fingerprint (865e810e80287aea2f88e9d3660075f63de88781b138f6b4a01af92206ee7548 -> daf0af7eafd003cc850cf66e22acf624ba77a7990cc71982213435accc45ee8e); no package constraints, suggestions, other policy fields or taint scope changed. At intermediate 0820f39, Source Audit, Release Candidate, Portable Native and Documentation passed; Security & Standards was cancelled by later commits (not a pass). Exact predecessor checks: HTTP/2 Independent Reference: skipped; Real Hosted Runtime Acceptance: skipped; Source Audit: success; Security & Standards: in_progress; Process Platform Correctness: skipped; Portable Native: in_progress; Swoole/OpenSwoole Coroutine: skipped; Release Candidate: success; Documentation — Sphinx RST: success. Persistent handles, descriptor copy, byte-path transport, native sync and same-directory replacement are implementation candidates, not release-qualified. One reserved worker per handle, one outstanding job per handle, synchronous subprocess retirement, explicit close, controlled-directory TOCTOU and forced-kill private stage/uncertain replacement outcome remain documented boundaries. No automatic recovery, crash durability, kernel AIO, throughput superiority or independent certification inferred.

The main phase/candidate/OPT tables are the authoritative current dispositions; the chronological evidence below records historical findings as they existed at each revision, including pending states since superseded. Partial means work exists but the full acceptance contract is not closed. Blocked means a concrete dependency remains; pending means no verified implementation disposition yet. No completed phase inferred from an inventory or skipped checks.

### P00 active evidence and findings

- P00-01a (FLOW-02, TYPE, PERF, EXEC-01/03): planning HEAD `1b9ed7eee2fe1256954457d17e5956536685602a` had seven successful PR workflows and failed Security & Standards ([run 49251875258](https://github.com/infocyph/Runwire/actions/runs/49251875258)). PHPStan passed on PHP 8.4/8.5/8.6; Psalm reported four identical errors on each version (empty resource-sample max and two dead fixture initializations). Require nonempty evidence, preserve both socket-close outcomes, remove only redundant initialization. Changed three files; exact-head CI pending.
- P00-01b (OPS-05, FLOW-02): PHP 8.4 prefer-lowest QA had 1148 passes and one failure in SupervisorLifecycleTest: only one of four required live HTTP/TCP/UDP generations responded. Investigate supervisor signal/reaping and fixture synchronization; no weakened assertion, retry masking or timeout-only fix. SignalBridge snapshot/clear had a real async-signal lost-update window; mask owned signals around transfer and restore prior mask before invoking consumer. Add signal delivery/mask restoration regression. This is a confirmed independent race, not yet proof of the original QA failure's root cause. Exact-head QA pending; investigate fixture if failure persists.
- P00-02 (COMPAT, CONFIG, PERF, FLOW): preserve historical 4.0.1 certification separately, establish 4.1.1 and pinned-main API/behavior/measurement evidence, enforce dependency/source budgets, record tooling identity, include runtime worker changes in source-audit triggers, reconcile concurrency and explicitly restore deferred qualification. Pending.
- P01/P04–P15 audit additions: cgroup hierarchy awareness (RUN04), IPC aggregate byte admission (PRC11), byte-preserving path encoding (FS09/SEC12), registration failure atomicity (EVT10/COR), tenant contention fairness (NET/HTC), fault injection on ownership transfer (SEC13), retained resources after churn (OPT30), machine-readable native/host capability matrix (HST). These refine existing IDs, not new independent feature engines. Historical planning finding; subsequent implementation is recorded below.

- P00-01c (FLOW-02, TYPE, OPS): [run 49253867655](https://github.com/infocyph/Runwire/actions/runs/49253867655) confirmed Psalm passed but PHPStan rejected redundant sample guards and native mask output type; all QA variants failed the new empty SIG_BLOCK test and Pint reported SignalBridge style. Construct two explicit trials per mode, retain ABBA order, use two measured resource values, validate mask output, test with a real nonempty signal set and restore caller mask. Original live lifecycle regression passed in inspected 8.4 logs; causal attribution remains unproven. Exact-head validation pending.

- P00-02a (FLOW-01/02, CONFIG, SEC10): source-audit triggers, lint and risk scan now include runtime worker files; master-plan updates also trigger evidence collection while the plan exists. Existing source scan and gates retained. Hosted validation pending.

- P00-02b (COMPAT, CONFIG-02, EXEC-03): published annotated 4.1.1 tag resolves to pinned main 0576e233b99b67489e41258837f5ea01b1c6944d. Source audit now checks out exact PR head, retains historical 3.1-to-4.0 ledger gate, captures 4.1.1 declaration diff, enforces require/require-dev/suggest equality against verified Composer blob, hashes artifacts. Full additive compatibility dispositions (including added interface methods and enum cases), behavioral evidence, and resolved tooling provenance remain pending. CI pending.

- P00-02c (PERF, MEM, CONFIG): release candidate measures every PHP entry in the production archive, rejects missing tracked src/runtime PHP or duplicate entries and mismatched file sizes, records exact revision and size evidence, enforces 3,500,000-byte plan maximum (2,500,000 preferred). No source relocation to avoid measurement; package surface restrictions unchanged. Hosted validation pending.

- P00-02d (FLOW-01, PERF, OPS-08): certification concurrency now keys on immutable candidate SHA and cancels duplicate runs for that exact revision; independent revisions retain their own evidence. The opt-in 30-minute soak and full A/A/A/B gates remain unchanged. 4.0.1 historical comparator is still active until scripts, topology evidence, tests and workflow are migrated coherently to 4.1.1; no certification claim. Hosted validation pending.

- P00-02e (COMPAT, EXEC-03): previous HEAD 54c28ac passed Source Audit ([49255555462](https://github.com/infocyph/Runwire/actions/runs/49255555462)), Release Candidate ([49255555553](https://github.com/infocyph/Runwire/actions/runs/49255555553)) and four other workflows; three outstanding at observation. Enforce existing declaration preservation and reject added methods on existing interfaces or cases on existing enums pending explicit compatibility decision. Internal body changes/new independent types remain allowed by this 4.1.1 gate; historical ledger retained. Source manifest limitations (inheritance/type modifiers/behavior) remain subject to audit. New head pending.

- P00-02f (PERF-01, CONFIG, EXEC-03): matched certification now records exact lock hashes, resolved package versions/references, PHP/Composer identity, loaded extensions and PHPForge engineering-guide hashes for both checkouts; mismatched resolved package sets fail closed. No Composer declaration changes or lockfile committed. Frozen workflow not run; confirm installed PHPForge resources and comparator compatibility in hosted CI.

- P00-02g (PERF, COMPAT, EXEC-03): migrate active frozen comparator to published 4.1.1 (0576e233b99b67489e41258837f5ea01b1c6944d), align benchmark labels, topology metadata, 4.2 candidate Composer consumer fixtures, structural assertions and current performance handbook. Existing historical evidence retained in git/history and plan; no comparison results rewritten. All five paired 180s trials, bidirectional A/A, A/B, latency/RSS gates and 1800s soak remain. CI pending; opt-in frozen run still required.

- P00-01d (FLOW-02, TYPE, STRUCT): [run 49255556157](https://github.com/infocyph/Runwire/actions/runs/49255556157) reported 4 PHPStan diagnostics on test native mask output and one Psalm redundant guard in SignalBridge; PHP 8.6 stable Pest passed but Pint still rejected SignalBridge. Explicitly document PCNTL successful out-parameter list<int> at call sites (not analyzer suppression), remove contradictory array check, normalize constructor brace position and blank line before try. Other lanes cancelled by newer commits; exact-head CI pending.

- P00-02h (PERF, FLOW, EXEC-03): restore previously disabled topology and affinity gates in the opt-in matched certification job on the exact benchmark runner, instead of redundant unrelated package matrix runners. Pin topology candidate to checkout SHA, validate baseline and physical-core separation, enforce taskset availability, retain full topology artifact with matched evidence. Remove three dead package workflow steps only after moving their checks to the authoritative job. Full frozen certification pending.

- P01-01a / FS09 / PRC11 / SEC12 (SEC, DATA, TYPE, EXEC): reviewed ProcessExecutor::submit, AsyncFileSystem request encoding, worker protocol contract and ProcessExecutor tests. Confirmed JSON_INVALID_UTF8_SUBSTITUTE on request arguments could alter a byte-sensitive path. Reject encoding errors before queue admission, avoid consuming job identifiers on invalid packets, preserve HMAC/packet-size bounds and Base64 binary payloads. Add regression for rejection, unchanged counters/timers and subsequent valid operation; document UTF-8-only path limitation pending a lossless arbitrary-byte protocol. No worker sanitizer or taint policy changes. Full byte-preserving support, queue-byte budgeting and full source audit remain pending. CI pending.

- P00-01e (FLOW-02, STRUCT): [run 49256585578](https://github.com/infocyph/Runwire/actions/runs/49256585578) passed all three analyzer lanes; inspected QA logs passed Pest and reported only two Pint findings. Restore original known baseline constructor formatting and insert required blank line before try in ProcessExecutor. Seven other workflows passed on c39c25e; process-platform queued. Exact-head verification pending.

- P01-01b / PRC11 / MEM (DATA, PERF, SEC): reviewed ProcessExecutor admission, settle/cancel/close/pump and ExecutorIpcTrait request lifecycle. Add constant-time 16 MiB aggregate retained request-packet admission, released exactly once on settlement, including cancel; count cap and 1.6 MB per-packet cap retained. New explicit safety ceiling may reject previously admitted large queues; document this policy. Does not bound transient serialization, callbacks, worker buffers or total RSS. Regression tests overflow, refund, re-admission and no subprocess for cancelled queue. CI pending.

- P01-01c / PRC11 / OPT30 (PERF, MEM): peak queued counting now subtracts active worker ownership from job count, scanning at most 64 workers instead of up to 10,064 jobs per submission. Same ownership formula as diagnostics, no new state or public signature. Exercise peak pending count with active worker and cancellations. Performance measurements and CI pending.

- P01-02a / RUN04 (TYPE, DATA, MEM): review SystemResourceProbe and cgroup tests. Avoid cpuset span overflow before addition, reject malformed or unrepresentable CPU quota/period values conservatively at one CPU, retain unlimited sentinel semantics. Add overflow/malformed fixtures. No per-request reads or platform contract changes. CI pending.

- P01-02b / RUN04 (DATA, MEM, OPS): discover bounded unified cgroup v2 membership from procfs for verified conventional root mounts; evaluate minimum CPU quota, effective cpuset count and finite memory across visible ancestors, including unlimited leaf with limited parent. Reject traversal, excessive path depth and unverified nested mount mapping. Root fallback remains for mount namespaces with non-root mount mappings, custom mounts, and legacy v1; full v1 hierarchy/custom mount support and zero memory capacity representation remain open. This is startup/resource-probe work, not per-request sampling. Regression covers parent limits and rejected mappings; CI pending.

- P01-02c (FLOW-02, STRUCT, RUN04): [49258245084](https://github.com/infocyph/Runwire/actions/runs/49258245084) PHPStan reported class cognitive complexity 100 and quota/directory method complexity 25/16; inspected PHP 8.4-lowest and 8.5-stable QA passed. Extract genuinely distinct mount discovery into internal CgroupHierarchy, separate v1/v2 quota parsing and retain the existing probe API. Enumerate the new internal type in the historical declaration ledger without relaxing its equality gate. PHPForge authoritative guide blob rechecked unchanged c1f68be02b22a4d3377b7be91f563b12e7f68955. Hosted verification pending.

- P00-03a (PERF, CONFIG, OPS, EXEC-03): published 4.1.1 push records recovered at exact SHA 0576e233. [Package workflow 48097328563](https://github.com/infocyph/Runwire/actions/runs/48097328563) passed, artifact IDs 16184835842 (8.4), 16181749918 (8.5), 16184417731 (8.6); [source audit 48097328496](https://github.com/infocyph/Runwire/actions/runs/48097328496) artifact 16182743765; [Security & Standards 48098201570](https://github.com/infocyph/Runwire/actions/runs/48098201570), portable 48097328339 and Swoole 48097328386 passed. [Process platform 48097328459](https://github.com/infocyph/Runwire/actions/runs/48097328459) passed all three Windows lanes and macOS 8.5; macOS 8.4/8.6 cancelled; historical frozen A/A certification not found. Added label-triggered baseline-only workflow using published code for both sides, immutable tooling SHA, same five paired 180s trials and 30s warmups, bidirectional gates, topology, resolved dependencies and structural footprints. No release preflight bypass: this run is explicitly not release certification. Calibration results, broader resource budgets and unqualified platform lanes remain open.

- P01-03a / EVT10 / PRC11 / COR (CORE, FLOW, TYPE, MEM): inspect executor admission, cancellation source/token/subscription/state, deadline and callback ownership. Confirmed exhausted token observer slots could throw after job/packet admission and strand capacity; loop defer registration could leave pumpScheduled latched. Roll back still-owned admission, refund packet/count, release subscription/timer, compact pending tombstones; update peak only after successful registration and reset failed pump scheduling. Preserve synchronous terminal cancellation semantics and do not invoke completion for a rejected admission. Add saturated-observer regression with capacity recovery. Further injected delay/defer and worker retirement failure tests remain open. Hosted verification pending.

- P01-03b / EVT10 / HST / SEC13 (CORE, FLOW, COMPAT, MEM): inspect native Swoole reactor, SwooleLoop defer/idle scheduling, SelectLoop/EventLoop registration and TimerQueue. Native false defer result now fails explicitly; SwooleLoop removes its callback on failed registration and clears the failed idle-check latch. Inject rejection in fake host reactor and verify zero retained callbacks and subsequent scheduling. Actual host behavior remains subject to independent hosted workflow. Also fix observer regression callback capture and probe formatting before CI. No new public API or dependency. Pending exact-head checks.

- P01-04a (EXEC-01/02/03, FLOW, TYPE, CONFIG): actual content-level first-pass inspection of all 18 src/Process PHP files (declarations, execution/termination, I/O and cleanup boundaries); detailed review of CommandValidator, ProcessRunner, ProcessHandle and ProcessTerminator, noting inherited environment allowlist, argv execution, bounded ownership and platform limits. No blanket semantic certification: investigate detached-child lifetime, descendant identity/reaping and process-start rollback under injected faults in P10/P14. Reviewed cancellation state/source/token/subscription, RequestDeadline, RuntimeContext, RequestResetterRegistry, RequestFinalizer, ApplicationShutdown, TraceScope and event-loop registration/timer boundaries; review exceptions/finalizer cleanup further. Add exact-head CI inventory of every tracked file, hash/byte/lint evidence for each production PHP, triggers for all QA/tools/benchmarks/workflow/plan changes. Inventory is explicitly not semantic review completion. [Source Audit 49259936765](https://github.com/infocyph/Runwire/actions/runs/49259936765) identified only two unexpected body changes (NativeSwooleReactor, SwooleLoop), no changed declarations: enumerate those two reviewed body changes in historical ledger while keeping both API gates intact. [Baseline calibration 49259409303](https://github.com/infocyph/Runwire/actions/runs/49259409303) confirmed immutable checkouts/environment/structural footprint steps passed and A/A running. Exact-head QA and further semantic audit pending.

- P00-03b / P01-04b (FLOW-02, TYPE, COMPAT, EXEC-03): baseline process-platform rerun [48097328459](https://github.com/infocyph/Runwire/actions/runs/48097328459) now passed all six Windows/macOS PHP 8.4/8.5/8.6 lanes, resolving the historical cancellation gap. Source Audit [49260353532](https://github.com/infocyph/Runwire/actions/runs/49260353532) at bb3d142 passed historical and published API gates, dependency guard and full 387-production-file lint/inventory; [artifact 16738460340](https://github.com/infocyph/Runwire/actions/runs/49260353532/artifacts/16738460340). Release Candidate, Portable Native, HTTP/2 independent reference, Sphinx, Swoole coroutine and real hosted acceptance passed at that revision. Analysis 8.5/8.6 failed after the rollback work; 8.5 Psalm log identifies five missing throws annotations in executor submit/pump, Swoole defer/idle check and injected reactor fixture. Document actual propagated exceptions; no suppression or behavior change. Latest revision still requires exact-head verification. All-file mechanical inventory is complete, not all-file semantic review. Baseline-only A/A run 49259409303 remains pending; broad measured resource budgets and per-file semantic/rule dispositions remain open.

- P00-03c / P01-04c (FLOW-02, TYPE): [49261138747](https://github.com/infocyph/Runwire/actions/runs/49261138747) all six QA lanes and PHPStan passed; all three Psalm lanes reported identical 11 missing throws annotations propagated by rollback scheduling, in ExecutorIpcTrait, AsyncFileSystem, SwooleLoop and AsyncDnsResolver. Inspect call-site ownership and document actual Throwable propagation. No suppression, gate weakening or runtime change. Eight other workflows passed at 26ac060. Exact-head verification pending.

- P02-01a / HTS01 / OPT17 (STRUCT-04/05/08/10, TYPE, SEC, PERF): review ContentLengthParser, ResponseSemantics, RequestHeaderValidator, AuthorityValidator, H1 request syntax and H1 response head parser. Reuse existing canonical unsigned-decimal parser in ResponseSemantics, retaining response-specific exception class/messages, equal repeated lengths, overflow and conflicting-length rejection, and validate all values before conflict rejection. Use scalar agreement tracking rather than building/uniquing parsed array. No protocol-specific H1/H2 duplicate-field policy changes. Add boundary regression tests (absent/zero/leading zero/max/overflow/conflict/malformed); no new type or dependency. Hosted correctness and matched performance evidence pending.

- P02-01b / HTS01 (STRUCT, SEC, TYPE, COMPAT): H1/H2 native response writers still implemented their own decimal normalization. Both now use ContentLengthParser, preserving protocol-specific validation ordering, error types/messages, field limits, header count and duplicate-length decisions. Keep H1/H2 framing and stream scheduling separate, including existing one-shot response and shared ResponseTerminalState contracts. Enumerate the H2 writer's body-only change in the historical ledger. Existing native response suites and P02-01a parser regressions cover the behavior; exact-head QA and matched hot-path measurement remain required.

- P01-05a / NET01 / EVT10 / SEC13 (CORE, FLOW, TYPE, OPS): review ConnectionScopeOwnership, lifecycle and close-observer traits, ConnectionCallbackOwnership, Connection finalizer, LoopFactory, RuntimeSelector, RuntimeCapabilityResolver, HostDriverFactory and worker recycling. Confirmed rejected deadline registration retained a token observer, allowing a rejected owner to later abort an otherwise unbound live connection. Release partial attachment on timer rejection and always dispose an immediately expired binding even when a close callback throws. Add injected host-timer failure regression and rebind/cancel checks; preserve existing timer and token ownership semantics. Historical body change enumerated. Transfer rollback (including same-token replacement), close cleanup after backend cancellation errors, and broader ownership fault matrix remain open. CI pending.

- P00-03d / P01-05b / P02-02a (FLOW, COMPAT, PERF, STRUCT, EXEC): Source Audit [49263038709](https://github.com/infocyph/Runwire/actions/runs/49263038709) reported exactly three unexpected source-only changes from scheduling exception documentation, with zero unexpected declaration changes. Enumerate ExecutorIpcTrait, AsyncFileSystem and AsyncDnsResolver without weakening either API gate. Pin quantitative acceptance formulas to existing code, explicitly separate unavailable metrics and baseline-relative policy, and record canonical ownership/remaining overlaps. This register is a closure checklist, not a completed performance or semantic audit. No dependency, threshold or public declaration changes. Exact-head verification pending.

### P00 quantitative acceptance register

Pinned source: published 4.1.1 / main 0576e233b99b67489e41258837f5ea01b1c6944d. Source, API/dependency guard, package and platform evidence recorded above. Retain 4.2 as the additive target; a breaking redesign is not authorized. All metrics must identify workload, revision, runner/OS, PHP/extensions, actual duration, concurrency and success denominator.

| Metric / boundary | Existing hard budget or closure policy | Evidence source / status |
| --- | --- | --- |
| Correctness | All attempted requests successful, zero errors/timeouts/validation failures for successful-response certification workload | Published A/A passed; final candidate A/B P17 |
| Sustained throughput | Candidate median successful RPS >= 98% of baseline; five 180s trials each, 30s warmup, both CV strictly below 2.5%; A/A bidirectional | regression_compare.php; published A/A passed; final candidate A/B P17 |
| Tail latency | p95 and p99 individually <= 115% of baseline OR <= baseline + 0.5ms | regression_compare.php; published A/A passed; final candidate A/B P17 |
| Peak tree RSS | <= 110% of baseline + 4 MiB; explicitly summed VmRSS, not PSS | regression_compare.php; published A/A passed; final candidate A/B P17 |
| Resource plateau | 1800s soak; >= 1740s observed sample span; >= 8 early and late samples (15–35%, 70–90% windows); late median RSS <= 115% early + 32 MiB; FD <= early + 8; process count <= early + 1 | soak_resource_profile.php; frozen release soak still required |
| Worker retained state | Late allocated heap <= 115% early + 16 MiB; GC roots <= early + 2048; OPcache <= early + 8 MiB; >= 100 valid samples and required windows | soak_runtime_telemetry.php; frozen soak still required |
| Source size | <= 3,500,000 tracked production archive PHP bytes; preferred <= 2,500,000 | release-candidate package gate; passed previous revisions |
| Load generator | CPU headroom < 85% of one core in capacity sweep; separate physical server/client cores in matched runs | c4_wrk_capacity_sweep.sh, release_cpu_affinity.py |
| CPU per successful request | Report process-tree CPU time divided by verified successes; compare matched medians, retain or improve baseline unless explicit measured tradeoff approved | Raw sustained trial CPU percent/duration/success counts exist; extract actual values after baseline artifact |
| Syscalls and network cost | Normalize measured server read/write syscalls and client wire bytes by successful requests; report instrumentation scope, keep baseline-or-better unless approved tradeoff | http1_sustained_bench.php raw records; not yet certified |
| PSS, native allocator, cgroup usage | Record separately (unavailable != zero); no numeric threshold asserted without valid baseline; no RSS-as-PSS substitution | Missing broader measurement; mandatory P17 blocker |
| FD/connection/queue pressure, idle wakeups and density | Report peak occupancy, post-drain retained resources and idle CPU/wakeup rate under identical limits; preserve hard existing queue/connection budgets and compare measured baseline | Existing diagnostics and capacity sweep; broader baseline values still required |

Do not silently turn the last three diagnostic/measurement policies into claimed passed hard thresholds. Preserve current comparator, soak and preflight gates; additional measured workload budgets must be agreed based on actual data, without retroactively relaxing failed measurements.

### P02 canonical ownership register

| Boundary | Current canonical implementation / decision | Status |
| --- | --- | --- |
| Decimal message framing | ContentLengthParser; ResponseSemantics and native writers delegate; H1 request/response and H2 policy retain distinct duplicate-field/framing rules | Consolidated in P02-01a/b; QA passed at 725d527; frozen workload verification P17 |
| Terminal response observers | ResponseTerminalState shared by native writers and callback writer; transport-specific draining remains distinct | Existing owner reviewed, further cleanup/fault evidence pending |
| Reactor selection | LoopFactory and LoopInterface; native Select/Event and host Swoole preserve backend ownership, TimerQueue owns Select heap | Existing boundaries reviewed; EVT01 registration/fairness gaps remain |
| Connection token/deadline binding | ConnectionScopeOwnership plus ConnectionLifecycleOperationsTrait; callback-slot owner is separate from lifetime owner | Attach and replacement rollback implemented; backend cancellation failure audit remains |
| Outbound H2 | Http2ClientSession (single exchange) and Http2ClientMultiplexSession (connection-scoped streams), shared Frame/HPACK parsing; evaluate common protocol state before removing either | Pending detailed parity audit |
| WebSocket | WebSocketSession, WebSocketFrameParser and WebSocketWireCodec; keep direction-specific masking, validation and wire contracts | Wire length encoder consolidated; boundary QA passed at 725d527; peer and measured parity P16/P17 |
| Native vs hosted runtime | RuntimeSelector, RuntimeCapabilityResolver and HostDriverFactory; native prefork/single-process and host-owned listener/reactor distinct | Existing boundary identified; lifecycle overlap review pending |
| Process and executor | ProcessRunner/ProcessExecution/ProcessHandle and worker IPC ownership; no implicit blocking process runner in reactor | P01 process first pass done; shared async ownership P10 pending |
| Metrics/error/cancellation classification | RequestFinalizer, runtime metrics and cancellation state; retain distinctions among failure types | Detailed classification review pending |

- P01-05c (FLOW-02, TYPE, STRUCT): [49263555471](https://github.com/infocyph/Runwire/actions/runs/49263555471) all three analysis lanes failed; inspected log reports eight propagated Throwable diagnostics in executor read/write, cancel, expiry and pump. Document the actual propagation through these methods and direct filesystem/DNS cancel wrappers; preserve cleanup and caller-visible exceptions. Inspected QA passed Pest and all other tools except Pint on ConnectionScopeOwnership; normalize constructor layout and blank line before try. Eight other workflows passed including Source Audit. Exact-head verification pending.

- P01-05d / NET01 / SEC13 (CORE, FLOW, MEM): preserve the old connection binding until replacement attachment succeeds; rejected observer/timer registration leaves the original cancellation authority intact. If the new attachment synchronously closes the connection, dispose the new binding without resurrecting ownership. Add injected replacement-timer rejection regression. A same-token transfer may now require an additional temporary observer slot; if unavailable the old binding remains, rather than discarding authority. Cleanup when the backend itself refuses cancellation remains a separate open fault case. Historical body change enumerated. CI pending.

- P02-02b / WS01 (STRUCT-04/05, TYPE, SEC, PERF): consolidate duplicate minimal frame-length encoding in WebSocketWireCodec into one private header encoder; preserve separate client opcode/payload validation, fresh cryptographic masks, FIN handling and server unmasked output. Keep incremental peer parsing independent. Test exact known wire boundaries 0/125/126/65535/65536 in both directions and independently decode mask. Historical body change enumerated; matched WS workload performance not yet established. CI pending.

- P01-06a / COR / EVT10 / SEC13 (CORE, FLOW, MEM, TYPE): full source inspection of CancellationWait, FutureSuspension, LoopWaitSuspension, SuspensionState, FutureState, ReadyQueue, PrimitiveWaiter, ChannelSendWaiter, Future, Deferred and CoroutinePolicy; targeted FiberScheduler, CoroutineRuntime and CoroutineScope registration/dispatch paths. Confirmed two partial-registration leaks: deadline timer rejection after cancellation subscription, and future waiter capacity failure after cancellation observation. Roll back both, document propagated exceptions, add regressions for saturated future and injected host timer rejection. Existing FutureState waiter cap and FIFO ReadyQueue retained. Further scheduler defer failure and primitive lifecycle review required. Historical body changes enumerated. Hosted verification pending.

- P01-06b / COR / SEC13 (CORE, FLOW, MEM): review Barrier, Mutex, Semaphore and Channel in full. Mutex/semaphore/channel wait entries are removed in finally; barrier uniquely retains an arrived-party count and previously broke its generation only on cancellation. Any failed wait before commitment must break that generation, including observer/timer registration rejection; otherwise a subsequent arrival could count a phantom party. Extend failure handling while preserving generation/commit semantics; test exhausted cancellation capacity, generation break and subsequent reuse. Repeated waiter selection across primitives remains a consolidation candidate; distinct permit, mutex and message-transfer semantics must stay separate. Historical body change enumerated, CI pending.

- P02-02c (TYPE, FLOW-02, WS01): [49265293220](https://github.com/infocyph/Runwire/actions/runs/49265293220) all six QA lanes and PHP 8.4 analysis passed; PHP 8.5/8.6 analysis failed on four chr() codepoint ranges in shared encoder. Express actual private header input ranges, use arithmetic for disjoint flag and opcode/length bits; no narrowing suppression or output change. Exact-head verification pending.
- P00-03e (PERF, EXEC-03): [published baseline calibration 49259409303](https://github.com/infocyph/Runwire/actions/runs/49259409303) completed successfully. [Artifact 16740560932](https://github.com/infocyph/Runwire/actions/runs/49259409303/artifacts/16740560932), SHA-256 86064c1606225f24d361519898a8b46d3ac6e18d31fd5c8587d1518f9dbe3e9c. Published-vs-published median successful RPS 10853.849 / 10869.334, max CV 0.182%, p95 2.47ms and p99 2.58ms on both, peak process-tree RSS 131481600 / 132358144 bytes; both directional comparator verdicts passed. Baseline source 0576e233; calibration tooling 336d899; not a candidate A/B or release certification. Retain raw artifacts and require same-runner repeat at frozen candidate. Broader workload/native/PSS evidence remains open until release qualification.

- P00-04a (FLOW-01, OPS, COMPAT): maintainer approved deferring selected expensive GitHub checks until release readiness. Keep PHPForge full 3-version analysis/6 QA lanes, Source Audit/API/dependency checks, package/source-budget guard, portable native and relevant docs on development PRs. Gate independent hyper-h2, real FPM/FrankenPHP/RoadRunner, Swoole-family and Windows/macOS matrices on non-draft PR or persistent release-qualification label; add labeled/ready_for_review triggers and manual dispatch while preserving existing main push lanes. Draft PR skip is explicitly not a pass. Before P16–P18 closure, require all four matrices actually successful for final exact revision, not skipped, plus security/QA and frozen certification. No repository branch protection changes or weakened test assertions; run targeted matrix early when necessary. Hosted workflow syntax and gate behavior pending.

- P03-01a / OPT05–06 (PERF, MEM, DATA): ByteQueue discard now releases the shared budget once per discard instead of per consumed chunk, and full discard resets storage without iterating each chunk. Preserve partial head offsets, ordering and exact accounting, including another queue sharing the same budget; regression exercises zero, 128 chunks, partial discard, full drain and reuse. Full source review of ByteQueue and ByteBudget; existing single-chunk peek/read paths retained. Source ledger synchronized. Actual throughput/CPU comparison pending; no performance claim.

- P03-01b / OPT10 (PERF, TYPE, DATA): inspect TimerQueue, monotonic deadline conversion and SelectLoop dispatch. Convert validated repeat interval to integer nanoseconds once and use it both as first delay and repeat interval; one-shot delay retains zero-allowed validation. Preserve ordering, overflow checks, cancellation and callback semantics. Add sub-resolution and zero repeat rejection/cleanup regression. Heap compaction and high-descriptor behavior remain EVT review targets. Source ledger updated; measured effect pending.

- P03-01c / OPT14 (PERF, MEM, DATA): review TaskLocalState, TaskLocal and TaskLocalInheritance. Fork uses PHP array copy-on-write for all-SNAPSHOT entries rather than eagerly allocating and inserting an independent map; NONE entries are removed only in the child. Preserve original shallow snapshot semantics, strong key identity, child/parent isolation and defaults. Mixed inheritance can still require an array copy; measure both distributions before declaring an improvement. Regression covers independent mutations, two children and private entries. Historical ledger synchronized. CI/profile pending.

- P03-01d (PERF-01, EXEC-03): add opt-in targeted development profile for aggregate byte discard, repeat timer churn and all-SNAPSHOT/mixed task-local forks. Same source workload copied to published 4.1.1 and exact candidate, five alternating paired runs, single allowed CPU, PHP 8.6, identical OPcache configuration, checked outcomes and per-workload median/CV/heap deltas. No new runtime dependency, automatic routine benchmark or relaxed certification threshold. This is diagnostic microprofile evidence only, not HTTP/host or frozen A/B certification. Run once on the optimized revision and record results; regressions require review. Final P00–P03 release qualification remains tracked.

- P03-01e / P02-02d (FLOW-02, TYPE, STRUCT): [49267247407](https://github.com/infocyph/Runwire/actions/runs/49267247407) analysis found 2 PHPStan stale inferred budget-value diagnostics across queue mutation and 11 Psalm internal-access diagnostics in the benchmark's root namespace. Move fixture into Runwire's benchmark namespace, use explicit reusable state verification at both mutation boundaries, and checked fwrite instead of forbidden echo. PHPForge comment policy rejected literal union for mask flag; document native-compatible int range and actual flag contract. The completed profile at 5e99b15 remains valid evidence for that revision; rerun fixture on corrected revision. No suppressions or production wire behavior change.

- P01-07a / OBS / OPT28 / OPT32 (OBS, DATA, MEM): review RuntimeMetrics, RuntimeMetricsSnapshot, RuntimeHealthSnapshot, DiagnosticsPolicy, GcPolicy, RuntimeMetricsAggregator and TraceScope. Worker snapshots already track queued-byte current/peak/limit; supervisor aggregate omitted all three, producing misleading zero pressure. Aggregate current/limit and sum per-worker peaks (upper bound, not simultaneous fleet peak), preserving schema and existing sample semantics. Regression exercises distinct worker limits/peaks/current usage and empty fleet. Retain per-worker allocator-vs-RSS distinction; nonfinite external metric samples, counter overflow and deeper error/GC classification remain audit targets. Source ledger updated; exact-head QA pending.
- P01-07b / OPT09 (STRUCT, SEC, MEM): full inspection of HPACK DynamicTable, Encoder, Decoder, StaticTable, IntegerCodec and HuffmanCodec. Bounded table eviction, integer overflow/padding/output limits and protocol-specific state remain distinct. Investigate immutable Huffman lookup sharing, per-insert array shifting, smallest pending table-size update after multiple peer SETTINGS changes and sensitive-header exact-index policy in H2/security work; do not alter compression state without independent peer qualification. Existing HPACK profiles available for subsequent measured candidate. No claim of full module certification.

### Development baseline closure and outstanding release gate transfer

- P00-04b: immutable 4.1.1 source, published package/QA/platform records, API/dependency/source guards, engineering authority, version decision, A/A and numeric acceptance policies established. Per maintainer instruction, P00 closes **development baseline preparation**; missing broad measured budgets, real independent final-host/platform/reference results, final candidate A/A/A/B and full soak remain explicit mandatory P16–P18 release blockers, not passing evidence. Recheck final exact source and all four deferred matrices before removing the plan. Existing main-push gates unchanged. [Source Audit 49267246838](https://github.com/infocyph/Runwire/actions/runs/49267246838), package 49267246782, portable 49267246994 and docs 49267246831 passed at 5e99b15. Draft extended matrices verified skipped, not certified. Full QA/analysis remain active; current-head result pending.
- P03-01f: [targeted profile 49267264659](https://github.com/infocyph/Runwire/actions/runs/49267264659) passed at immutable candidate 5e99b15ea669117379af0e3bace7f4dedf713f35 against 0576e233. [Artifact 16740192881](https://github.com/infocyph/Runwire/actions/runs/49267264659/artifacts/16740192881), SHA256 fdfaa0d0043d4b6488b6d4eba8945066d20197dadb491c44dd3cb5065ebe53cc. Five paired trials, 5000 iterations per workload. Discard medians 99374056/64884869 ns (-34.706%), repeat 359800611/269348149 (-25.140%), snapshot 12406035/8471686 (-31.713%), mixed 13483507/10608917 (-21.319%); maximum CV 1.806%; all checked outcomes passed. Peak incremental heap discard 1384/1384 B, repeat 49464/49464 B, snapshot 2032/376 B, mixed 2032/2672 B. Mixed task-local copy tradeoff is +640 B transient peak for 21.319% lower elapsed time; not a blanket memory improvement. Retain as measured candidate pending broader mutation-heavy/density evidence and explicit tradeoff acceptance. Re-run corrected fixture before final disposition; not full sustained RPM.
- P01 remains incomplete: only the enumerated source paths/boundaries have been semantically inspected; full tracked lint inventory is not full semantic audit. P02 remains incomplete until canonical ownership and remaining duplication candidates are dispositioned with behavior evidence. P03 remains incomplete: other OPT entries are explicitly pending, and targeted profiles cannot certify all 35 targets. Qualification deferral does not authorize skipping implementation or semantic review.

- P01-08a / P06-01 / NET14 / SEC13 (CORE, FLOW, MEM, SEC): inspect CachedDnsResolver admission, cached delivery, coalesced fanout and timer/token ownership. Extract common waiter detachment from completion, and rollback still-owned waiter when registration fails without invoking a rejected caller. Preserve synchronous completion, upstream ownership and coalesced cancellation. Regression: saturated observer with already scheduled deadline; rejected host defer on cache hit; capacity reusable, callbacks not invoked for rejected work. Source ledger updated. Existing published baseline and development gates unchanged; exact-head verification pending.

- P07-01 / HTS08 / SEC02 / SEC14 (CORE, DATA, SEC): HPACK encoder previously retained only the last peer table-size change; shrinking then increasing before a header block could leave peer compression history inconsistent. Emit smallest intervening size then final size, preserving dynamic eviction. Apply never-index policy before exact lookup (including empty sensitive static-table values). Regressions assert exact update bytes, peer dynamic reset/roundtrip and literal never-indexed prefix. No new public API or dependencies. Independent peer and matched workload qualification remain mandatory; no claim of full H2 certification.

- P04-01 / P05-01 / EVT10 / COR09 (CORE, FLOW, PERF, MEM): inspect CoroutinePolicy (ready capacity >= task capacity), FiberScheduler, ReadyQueue, Task, CoroutineRuntime, LoopWaitSuspension and FutureSuspension. Before creating an admitted task, register the deferred drain when outside an active drain; set drainScheduled only after successful asynchronous registration. During an active drain, existing bounded dispatch and end-of-batch rearm own scheduling. Rejected initial host defer therefore cannot strand a task or latch the scheduler. Test failed root admission and subsequent runtime reuse. Later externally triggered resume/rearm failure and task failure-observer fallback still require separate audit; no claim of comprehensive scheduler fault tolerance. Historical body change recorded; hosted CI pending.

- P12-01 / P13-01 / RUN11 / HST10 / SEC13 (CORE, FLOW, REQUEST, MEM): inspect ApplicationLifecycle, RequestFinalizer, RequestContext, RequestResetterRegistry, AdmissionController, ApplicationShutdown and WorkerDiagnosticsSampler. Lifecycle observer setup was outside the handler failure/finalization boundary after admission. Move it into the protected request execution and extract a private observer setup method; failed registration runs existing reset, accounting and admission release, never executes the handler. Regression saturates cancellation observers before admission, asserts completed context and zero active metrics, then admits another request at limit one. Shared runtime/host lifecycle retained; broader finalizer callback failure and actual hosted matrix remain open. Historical source ledger reconciled; hosted verification pending.

- P08-01 / HTC10 / SEC13 (CORE, FLOW, SEC, MEM): inspect HttpOutboundDispatcher, PooledHttp1Session, OutboundHttpHandle, Http2MultiplexConnection, Http2ClientMultiplexSession and Http2ClientHandshake. Register timer and cancellation observation before admitting an H2 stream or mutating HPACK; unwind failed admission without consuming a stream ID, and close transport if post-encode queue admission fails rather than skip a stateful compressed block. Extend two-stream socket-pair fixture with saturated observer rejection and timer/stream recovery. Existing same-origin verification and shared stream cancellation retained. Session encoding failure after compression, H1 pending-pool rollback and unified pooling/retry/streaming remain separate open work. Historical ledger synchronized; hosted CI and independent real TLS peer qualification pending.

- P09-01 / WS09 / SEC13 (CORE, FLOW, MEM): close handshake must not persist without its required deadline. Abort transport if close timer registration fails after writing a close frame, then surface the error; set pump latch only after successful defer, initialize nullable heartbeat handle for early teardown and drop message callback on terminal closure. Add fake-host deadline rejection regression asserting no remaining timer and closed transport. Constructor callback handoff failure and late observer/queue churn still require review. Historical source ledger updated; hosted verification pending.

- P05-02 / COR01 (CORE, STRUCT, TYPE, MEM): add additive CoroutineScope::map(array, callable, concurrency) for list inputs up to 100,000 values and 1–1024 cooperative workers, bounded further by existing scheduler admission. Fixed worker count, shared next index, input-order results; existing scope group owns failure/cancellation/join, no task per item or detached queue. Cooperative yield between items avoids monopolizing the reactor for synchronous callbacks. Tests exercise ordered results, concurrency two, empty input, invalid bounds and worker failure/cleanup. Explicit API and cap decisions are additive; no Composer changes. Historical declaration/source gate and exact-head QA pending. Streaming iterable results and map benchmark are not claimed.

- P11-01 / FS06 / FS09 (CORE, DATA, TYPE, SEC): inspect AsyncFileSystem, AsyncFileOperationsInterface, AsyncFileHandleInterface, ScopedFiles, ScopedFileTransfer and authenticated worker read/write/stat/path operations. Reject read/write ranges whose exclusive end would overflow signed integer before admitting IPC; check returned byte length against requested read length and require complete write count consistent with the worker contract. Regression verifies neither job nor worker is allocated for overflowing ranges. Existing worker path/taint sanitizer and Composer manifest unchanged. Direct worker dispatch validation, byte-preserving filename support, handle affinity/generation/cleanup and atomic replacement still open; do not label the current path-based facade an implemented handle interface. Hosted QA pending.

- P10-01 / PRC11 / OPT21 / OPT23 (PERF, MEM, DATA): review ProcessExecutor and ExecutorIpcTrait dispatch, write/read, retirement and response parsing. Replace repeated full unsent-tail substring copying with a worker-local offset into the same immutable admitted packet, copying at most 8192 bytes per write and releasing the buffer when transmitted. Preserve partial/zero-write handling, worker ownership, authenticated request bytes and aggregate packet limits. Regression queues large binary write then read with one worker and checks checksum and drain; existing full 1 MiB roundtrip retained. Measure IPC costs before claiming gain. Worker retirement when cancellation itself fails, nonblocking process handle and worker affinity remain open. Historical source ledger updated; runtime worker and Composer unchanged.

- P15-01 / OBS10 (DATA, OBS, SEC): reject nonfinite decoded duration values using the existing invalid-value-to-zero policy; saturate supervisor aggregate counts at PHP_INT_MAX rather than allowing float promotion/type failure. Preserve enum cardinality, snapshot schema and ordinary counts. Saturated values are a representable ceiling, not exact counts beyond the integer range. Regressions cover NAN/INF, finite/negative duration and scalar/protocol counter overflow. Hosted QA and export-cost measurements pending.

- Integration review: DNS detached callback PHPDoc distinguishes a nullable closure from a nullable callback return. Strengthen ordered-map failure regression to observe real sibling admission and externally shared cleanup counters. Prior head faa34275d68917cd24bbf2fcfb092785c37e5f91 passed all three analysis and six QA lanes in 49268200549, source audit 49268199983, package validation 49268200066, portable native 49268200343, documentation 49268200156 and corrected optimization profile 49268242278. These are historical evidence only, not qualification of subsequent batches. Intermediate runs may be cancelled by the configured PR concurrency policy. All new source requires exact-head development verification.

- Release scheduling: retain development QA/analysis/source/package/portable/docs; independent HTTP/2, Windows/macOS, hosted runtime and Swoole matrices remain gated by release-qualification or ready-for-review. Full frozen resource/performance qualification remains separately gated. P16–P18 cannot close until all implementation and qualification requirements are met; never count skipped or cancelled jobs as passes. P01–P15 are now in progress, not complete.

- Integration remediation / P05 / P07 / P09 / P12 (FLOW-02, STRUCT, TYPE): [49271482560](https://github.com/infocyph/Runwire/actions/runs/49271482560) failed all three analysis and six QA lanes; inspected PHPStan reported map() cognitive complexity 16 and HPACK encode() 17 (limit 12). Extract structured worker orchestration and pending table-size emission into cohesive private methods; retain original concurrency and wire behavior. Fix Pint ordering/spacing in encoder and DNS resolver, explicitly consume test request parameter, and initialize WebSocket heartbeat handle in constructor before callback registration rather than as redundant property default. Inspected Pest passed; previous exact-head source audit, portable native, package and documentation passed. No threshold, dependency or suppression changes. New exact-head validation pending.

- P05-03 / COR03 (CORE, STRUCT, MEM, TYPE): additive CoroutineScope::race() executes a bounded list of 1–1024 callbacks using the existing child group and deferred-result owner. First settled success or error wins; subsequent outcomes cannot overwrite it; group cancellation and join settle losers before return, using HOST_CANCELLED for intentional loser cancellation. Scheduler/task/observer limits still apply; no detached tasks, busy polling or new dependency. Regressions cover first success and first failure with sibling cleanup. This is a callback race, not arbitrary Future selection or first-success semantics; COR02/COR07 remain open. Historical changed-type ledger already includes CoroutineScope. Exact-head CI and performance evidence pending.

- P05-03a / P07-01a (FLOW-02, TYPE, STRUCT): [49273004439](https://github.com/infocyph/Runwire/actions/runs/49273004439) all three analysis and six QA lanes failed; inspected diagnostics found race list-contract contradiction, two stale inferred completion checks across a potentially suspending callback, HPACK encode complexity 13, and CoroutineScope style. Keep runtime list validation with array input annotation, check terminal Future state in distinct completion helpers after arbitrary callback execution, and arrange static helpers before private instance methods. Extract HPACK per-field emission with the same indexing and dynamic-table update order. Add two-running-callback regression to preserve first outcome. Source Audit, portable native, package and docs passed at 8e05d37; four extended matrices skipped intentionally. Exact-head verification pending; no analyzer configuration changes.

- P05-04 / COR02 (CORE, STRUCT, MEM, TYPE): add CoroutineScope::awaitAll() and awaitFirst() using existing Future/Deferred observation rather than spawning intermediary tasks. Input cap 1024; await-all preserves input order and throws observed failure in that order, not fail-fast across unrelated borrowed futures; await-first returns index/value or throws selected failure, with list-order tie resolution for already-settled futures. Neither takes ownership or cancels borrowed futures. All partial subscriptions are removed on failure/cancellation/return. Regressions cover completion order, reusable waiter capacity after rejected registration and already-completed input. Same-scheduler futures and existing waiter capacity are required for progress; cross-reactor bridging is not advertised. Exact-head CI pending, historical changed-type ledger already covers CoroutineScope.

- P05-05 / COR05 / EVT10 (CORE, FLOW, MEM): reviewed task terminal notification, group failure observer and scheduler dispatch. Task::notifyChange deliberately isolates observer exceptions; if registering the scope's deferred fail-fast check threw, that exception was swallowed and sibling cancellation could be lost. Extract failure-check registration and synchronously record/cancel on backend rejection, preserving original child error rather than scheduler registration error. Normal successfully registered checks retain the observation grace window; failure fallback intentionally does not. Regression injects one rejected host defer and verifies original error, sibling finally and zero retained timers/tasks. Rename terminal deferred helpers now shared by race and future selection. General reactor loss/rearm failure, multi-failure aggregation and cleanup under repeated backend failure remain open. CI pending.

- P08-02 / HTC10 / SEC13 (CORE, FLOW, MEM): review PooledHttp1Session, BoundedConnectionPool and OutboundHttpHandle. If caller-deadline registration fails after a queued pool acquisition, the original catch only cancelled/disposed its handle, leaving the pool timer and waiter until eventual dispatch. Complete the rejected handle and cancel the queued lease immediately; callback checks settled ownership before starting an exchange or reporting completion. Regression injects failure on the second host timer registration, with real loopback listener, and checks unchanged active lease, zero waiting count, restored timer/parent-observer counts and no rejected completion. Historical source ledger updated. Backend cancellation errors and session-wide close fanout remain open. Hosted CI pending.

- P18-01 / EXEC-02 (COMPAT, OPS, STRUCT): update concurrency handbook for bounded map/race/await-all/await-first, their distinct borrowed/owned cancellation semantics and host failure notification fallback. No release-readiness declaration. Record outstanding filesystem protocol decision: non-UTF-8 names remain explicitly rejected; implementing byte-preserving transport or persistent worker-owned handles requires changes to runtime/executor-worker.php and review of its file-wide hash-pinned taint-sanitizer policy in composer.json (four entries). The manifest freeze has been preserved; do not bypass the existing reviewed sanitizer or weaken its gate. Seek a narrowly scoped policy-only fingerprint refresh alongside audited worker code and regression tests when undertaking FS01/02/09. Intermediate 9a1a6f0 source audit 49273848200, portable 49273848177, package 49273848008 and docs 49273848204 passed; its Security & Standards run was cancelled by newer commits, not passed. 4ec96a3 source/package/docs passed, analysis cancelled. Exact-head CI remains required.

- P02-03a / P05-06 (STRUCT, FLOW-02, TYPE): [49274569061](https://github.com/infocyph/Runwire/actions/runs/49274569061) all six QA lanes passed, all three analysis lanes failed. Inspected PHPStan class complexity 89 (limit 80) in CoroutineScope; Psalm redundant null check following Pest integer assertion. Extract bounded map/race/borrowed-future composition into one internal ScopeComposition owner, leaving scope task/cancellation ownership and all public signatures intact. Keep runtime validation, input ordering, rollback and structured join semantics; no analyzer relaxation. Remove redundant test branch. Add exact internal type to historical ledger. Source audit, package, portable native and docs passed at b88897d; new revision verification pending.

- P05-07 / COR02 (CORE, FLOW, PERF): preselect the first already settled input before subscribing to pending futures. Previously an earlier pending future at its waiter limit could reject selection even though a later input was already settled. Preserve deterministic list-order selection, leave borrowed work untouched and avoid needless observer allocations. Regression saturates a pending future while selecting an already resolved future. Normalize extracted composition source formatting and remove unused internal scope argument for awaitAll; public signatures unchanged. Exact-head QA and analysis pending.

- P06-02 / NET14 / COR06 (CORE, DATA, OBS): cached DNS cancellation observer previously called public cancel(id), which classifies every explicit caller cancellation as HOST_CANCELLED. Preserve actual token cancellation reason in the shared waiter settlement path; direct public cancellation retains HOST_CANCELLED. Add parameterized coalesced DNS regression for all five cancellation reasons, including deadline, transport, worker shutdown and scope failure; unrelated waiter and shared upstream remain intact. Historical ledger already includes CachedDnsResolver. TTL boundary and negative-cache classification remain separate audit targets. Hosted CI pending.

- P05-08 / COR06 / EVT10 (CORE, MEM, FLOW): CancellationWait::start() was repeatable and could overwrite live subscription/timer handles, leaving the original registrations unowned. Make start idempotent and terminal after rejected registration; wrap subscription and deadline admission in one rollback boundary. Preserve normal cancellation callback and closed-state behavior. Regression checks duplicate start, one timer/observer, close, rejected restart and no post-close callback. Existing internal type and historical ledger retained. Repeated backend timer rearm/cancel failures remain open; exact-head QA pending.

- P06-03 / NET05 / NET06 (CORE, FLOW, MEM): inspect bounded pool grant/release/dispatch. Grant callback failure previously called release(), which recursively dispatched remaining queued waiters, potentially creating a stack proportional to the bounded but large waiter limit and replacing the original consumer error with a later one. Guard dispatch reentrancy, iterate grants, retain the first error and continue independent queued admissions. Regression queues 128 failing callbacks and one successful callback; checks FIFO order, first error, zero waiting/timers, exact releases and final active lease recovery. This does not certify arbitrary recursive user callbacks or reactor timer-cancellation failure. Historical ledger reconciled; exact-head QA pending.

- P01-09a / EXEC-02/03 / FLOW-02: reconcile current phase, task and OPT rows with committed implementation, distinguish partial and blocked work, record predecessor workflow outcomes and refresh source footprint. Fix missing blank lines between extracted CoroutineScope methods and replace Pest type expectation with PHPUnit assertIsInt (recognized by both analyzers) before unsubscribe. No production behavior or quality gate change. Current-head verification pending.

- P05-09 / COR04 / COR09 / SEC13 (CORE, FLOW, MEM): group() awaited its owned task but unconditionally closed the group's scope when the caller's await was cancelled. With a shared outer scope, the caller's task token need not own the group source; premature close could detach live children and timers. Explicitly cancel and await the admitted group task for cleanup when its caller's wait fails before completion, then close the scope; preserve the original caller error. Regression cancels a caller using a shared scope while a nested child sleeps and checks child cleanup precedes group shutdown. This relies on a functioning scheduler and cleanup waiter capacity; repeated backend loss remains open. Public signatures unchanged. Exact-head QA pending.

- P06-04 / NET06 / HTC11 (CORE, DATA, MEM): idle pool expiry previously depended solely on reactor timer delivery. Record a monotonic expiry on admission and reject expired entries at borrow even if the expiry callback has not run. Preserve existing transport/tenant identity and health checks, timer cleanup and FIFO ordering. Hoist immutable key lookup outside scan. Regression waits beyond a short TTL without running the reactor and asserts expired socket is closed, not reused, and timer released. The test intentionally uses real monotonic time, not a mock clock; final hosted verification pending. Historical type ledger reconciled. H2 retirement and full independent peer qualification remain open.

- P12-02 / RUN04 (CORE, DATA, OPS): SystemResourceProbe previously bounded CPU capacity using host count, cgroup quotas and cpusets but omitted the current Linux process affinity mask. Parse Cpus_allowed_list from /proc/self/status using existing validated sparse-set parser; take the minimum with existing candidates. Missing platform data leaves prior behavior unchanged; malformed present mask is conservative (one CPU). Regressions cover sparse affinity and malformed overlapping ranges. No new process spawning, dependencies, or memory-autoscaling claims. Host affinity and actual worker density measurement remain P16/P17 obligations; exact-head QA pending.

- P12-03 / RUN04 / FLOW-02 / STRUCT-01: simplify CPU minimum selection with host fallback for absent limits and flatten legacy quota validation. Preserve sparse affinity, missing, malformed, fractional quota and host limits; no detector or dependency changes. Existing SystemResourceProbeCgroupTest regressions retained; exact-head hosted analysis and QA pending.

- P03-02 / OPT05 / OPT06 / NET02 / MEM: Reset sparse chunk storage immediately after a fully drained multi-chunk read, retaining the shared budget charge of unrelated queues. Regression exercises repeated drain/reuse. Targeted performance and retained-allocation evidence still required. Hosted CI pending; no public signature, dependency, or gate changes.

- P07-02 / HTS08 / SEC02 / TYPE: Reject negative decoder cursor before PHP interprets it as a string index from the end. Regression verifies no cursor movement on rejected input. Independent HPACK qualification remains open. Hosted CI pending; no public signature, dependency, or gate changes.

- P07-03 / HTS08 / SEC02 / MEM: Reject oversized raw HPACK literals before substr allocation while retaining truncated-input precedence and Huffman output bounds. Regression covers an otherwise valid literal beyond decoded header budget. Allocation profile remains pending. Hosted CI pending; no public signature, dependency, or gate changes.

- P07-04 / HTS08 / SEC02 / TYPE: Validate unsigned 16-bit identifiers and 32-bit values before pack silently truncates them; valid unknown settings remain permitted. Regression checks both invalid boundaries and maximal valid values. Hosted CI pending; no public signature, dependency, or gate changes.

- P04-02 / EVT02 / EVT03 / OPT10 / MEM: Compact only currently queued live heap entries, not every active timer record: a repeating timer executing its callback is not in the heap until rescheduling. Regression forces cancellation compaction while that timer is executing. Churn profiling and all backend qualification pending. Hosted CI pending; no public signature, dependency, or gate changes.

- P08-02b / HTC06 / HTC13 / CORE (commit 2e2d742, originally labeled P08-02): H1 serializes the exact method token; safe replay must compare case-sensitive GET and HEAD instead of treating unknown extension methods as safe after uppercasing. Regression covers retry and redirect. Full replay classification remains open. Hosted CI pending; no public signature, dependency or gate changes.

- P07-05 / HTS10 / SEC02 / TYPE: Use equivalent ceiling division without overflowing when a positive byte count approaches PHP_INT_MAX; preserve independent control ceiling. Regression confirms saturation and bounded consumption. Hosted CI pending; no public signature, dependency or gate changes.

- P08-03 / HTC11 / HTS11 / SEC13: Settle every refused stream before surfacing the first consumer callback exception. Accepted streams remain owned until normal completion or transport shutdown. Regression covers one failing callback and two refused streams; independent peer certification remains open. Hosted CI pending; no public signature, dependency or gate changes.

- P06-05 / NET14 / COR06 / CORE: Record the shortest monotonic caller deadline and refuse successful delivery after expiry even when the loop has not dispatched the timer; unrelated coalesced callers still receive the shared result. The PHP_INT_MAX sentinel is treated as unlimited, which is beyond practical monotonic runtime range. Regression uses delayed upstream completion. Negative-result and cache qualification remain open. Hosted CI pending; no public signature, dependency or gate changes.

- P08-04 / HTC15 / MEM / TYPE: Preserve the one-byte over-limit probe and requested chunk bound while avoiding PHP_INT_MAX + 1 on the first body read. Existing binary streaming/trailer regression now runs at default and maximum integer limits. Broader backpressure profile remains pending. Hosted CI pending; no public signature, dependency or gate changes.

- P08-05 / HTC13 / SEC07 / CORE: Align direct H2 origin serialization with existing H1 proxy credential isolation; proxy authentication belongs to the proxy handshake and must not be sent to the target origin. Regression verifies rejection before stream admission. Full proxy/TLS qualification remains open. Hosted CI pending; no public signature, dependency or gate changes.

- P08-06 / HTC11 / SEC02 / CORE: encoding an over-limit outbound H2 block could advance the shared HPACK encoder without publishing the block. Retire request admission if this occurs; retain existing accepted responses for drain. Regression admits one response, rejects a large header block, refuses later admission and completes the accepted response. No new dependency or public signature changes. Full independent qualification and exact-head CI pending. Reconcile current candidate/OPT rows and distinguish the new P08-02b from historical P08-02.

- P01-10 / FLOW-02 / EXEC-02: Exact Source Audit output lists five source_changed types and no unexpected declarations. Add only Http1ClientRequestWriter, FrameWriter, HPACK Decoder/IntegerCodec and ControlFrameBudget to the historical sorted source inventory; no changes to declaration allowlist or gate. Hosted CI pending.

- P03-02a / FLOW-02 / EXEC-02: Resolve ByteQueue read complexity 14/12 by placing empty-storage reset in the common compaction owner and eliminating impossible single-part branch on multi-chunk path. Existing P03-02 shared-budget regressions retained; no hot-path gain claimed. Hosted CI pending.

- P06-05a / FLOW-02 / EXEC-02: Remove PHPStan redundant nullsafe property access and the PHP_INT_MAX unlimited sentinel. Calculate earliest explicit/token deadline once; watcher uses same absolute deadline. Deadline enforcement remains independent of timer dispatch. Existing DNS deadline regression retained. Hosted CI pending.

- P08-03a / FLOW-02 / CORE / TYPE: Reduce control() complexity with guard clauses, retain first failure and continue refused stream settlement. Propagate Throwable documentation through receive/processFrames; existing P08-03 regressions retained. Hosted CI pending.

- P04-03 / FLOW-02 / CORE / TYPE: If repeat rearm overflows the monotonic platform range, remove the timer instead of leaving a live record with no schedulable deadline. Regression directly exercises rearm overflow with a large interval. Hosted CI pending.

- P08-07 / CORE / FLOW: HTC03/SEC01: H2 emits END_STREAM on bodyless request HEADERS; reject conflicting nonzero or malformed Content-Length before HPACK mutation, matching H1 contract. Valid zero remains accepted. Hosted CI pending.

- P08-08 / CORE / FLOW: HTC16/HTS16: Route unrecognized frame types to the existing handshake extension handling regardless of stream ID; first-frame SETTINGS and contiguous header block checks remain enforced. Regression checks active and unallocated stream IDs. Hosted CI pending.

- P08-09 / CORE / FLOW: HTC15/TYPE: Validate returned chunk size against remaining total and chunk allowances before adding to accumulated body bytes. Reuse measured length for framing. Regression tests a misbehaving source. Hosted CI pending.

- P06-06 / CORE / FLOW: NET14/SEC13: Restrict validation catch to validation itself; successful consumer RuntimeException must not produce a second completion. Direct response-handler regression isolates the boundary without external DNS. Hosted CI pending.

- P06-07 / CORE / FLOW: NET14/COR06: Apply caller absolute deadline to ordinary late failures as well as successes; preserve already-classified cancellation reasons. Coalesced non-expired waiter still receives exact upstream result. Extend deadline regression. Hosted CI pending.

- P08-10 / CORE / FLOW: HTC13/SEC01: Reject raw whitespace/control bytes in the emitted origin-form target, aligning with H2 request-line validation while retaining percent-encoded spaces. Regression checks path and query. Hosted CI pending.

- P01-11 / EXEC-02 / EXEC-03: reconcile current candidate, phase and OPT rows with eleven new remediation commits and exact predecessor workflow evidence. Retain independent qualification and performance obligations. Historical DNS sentinel limitation superseded by P06-05a; no phase closed by inference. Final candidate checks remain mandatory.

- P08-03b / FLOW-02 / EXEC-02: Pint requires blank line before continue in the GOAWAY guard; no behavior change. Hosted CI pending.

- P06-06a / FLOW-02 / EXEC-02: Psalm MissingClosureReturnType on reflection result; annotate mixed without suppression. Hosted CI pending.

- P08-09a / FLOW-02 / EXEC-02: PHPCS unused parameter corrected by asserting actual requested allowance in malicious producer, while intentionally returning oversized data. Hosted CI pending.

- P09-03 / CORE / MEM / FLOW: WS09/WS08: close previously marked sent and closing even on rejected write; no deadline was armed, so direct application close could strand the session. Abort on rejection; retain original WriteResult and no false successful retry. Regression uses a bounded send buffer smaller than close frame. Hosted CI pending.

- P09-04 / CORE / MEM / FLOW: WS09/SEC13: after callback ownership transfers, initialization failure must abort the socket and release heartbeat/parser state, without touching a socket whose handoff was rejected. Regression checks oversized initial bytes and zero timers/read watchers. Hosted CI pending.

- P09-05 / CORE / MEM / FLOW: WS09/OPT30: closed sessions cannot deliver messages or drain notifications; ignore registrations after terminal teardown rather than retaining arbitrary user closures. Preserve fluent result and existing onClose immediate notification contract. Regression uses WeakReference to confirm no post-close callback retention. Hosted CI pending.

- P10-02 / CORE / MEM / FLOW: PRC05/FS05: preserve the effective absolute deadline on every job; check it immediately after dequeue and before worker allocation, independent of timer delivery. Test verifies an already expired job never starts a worker. This does not undo already issued filesystem operations. Hosted CI pending.

- P11-02 / CORE / MEM / FLOW: FS05/FS06: exercise actual filesystem facade over executor expiry-before-dispatch; zero deadline write must settle once, leave original file bytes unchanged and spawn no worker. Persistent handle protocol and sanitizer remain untouched. Hosted CI pending.

- P10-03 / CORE / MEM / FLOW: PRC11/OPT21/OPT30: when all jobs have settled, clear stale cancelled FIFO IDs even below the compaction threshold; retain bounded periodic compaction while live jobs remain. Regression cancels a queued job before dispatch and inspects pending queue count. Hosted CI pending.

- P05-10 / COR06 / OPT30 / MEM: release cancellation consumer closure at terminal close instead of retaining suspended-task captures for the lifetime of an externally held wait. Save consumer locally for actual cancellation delivery; existing once-only tests retained and add weak-reference regression. Hosted CI pending; no public contract changes.

- P09-06 / WS09 / SEC13: Connection handoff can synchronously close the transport, and registering a close observer on an already closed connection executes it immediately. Do not start heartbeat or append initial data after that terminal notification. Add host-defer rejection regression for P09-04 initialization rollback. Hosted CI pending.

- P01-12 / EXEC-02 / EXEC-03: reconcile current phase/candidate/OPT rows with eleven batches, exact predecessor CI evidence and production footprint. Preserve pending independent, platform and performance acceptance. No unsupported capability promoted; fresh candidate CI required.

- P05-10a / FLOW-02 / CORE / MEM: COR06/OPT30: test unique captured state instead of stateless closure and avoid expectation retaining the referent; move nullable non-readonly property into sorted property group. Hosted CI pending.

- P09-05a / FLOW-02 / CORE / MEM: WS09: weak-reference regression uses uniquely captured state, not possibly cached stateless closure; no production behavior changes. Hosted CI pending.

- P08-03c / FLOW-02 / CORE / MEM: Pint blank_line_before_statement applies before try following completed guard, not immediately inside guard opening brace. Hosted CI pending.

- P06-05b / FLOW-02 / CORE / MEM: Exact Rector diagnostic corrected using supported PHP 8.4 syntax. Hosted CI pending.

- P10-03a / FLOW-02 / CORE / MEM: PRC11: one FIFO filter handles idle and threshold compaction; removes duplicate drain loop and addresses executor class complexity plus try formatting. Hosted CI pending.

- P10-02a / FLOW-02 / CORE / MEM: PRC04/PRC05: transfer IPC assignment and watcher rollback to existing IPC owner, leaving pump responsible for admission and FIFO dispatch. Resolves nested complexity without new trait or gate changes. Hosted CI pending.

- P09-06a / WS09 / FLOW-02: sendClosePayload owns rejected-write abort; remove duplicate caller aborts. Handoff already invokes peer EOF synchronously; avoid duplicate deferred EOF. Initial parser append is no-op for empty input. Preserve initialization rollback and correct blank before try. Addresses class complexity; exact-head CI pending.

- P10-04 / CORE / TYPE / FLOW: PRC03/TYPE: validate produced chunk against remaining input allowance before addition, preserving the configured byte limit and avoiding integer overflow. Regression covers a multi-chunk input crossing its cumulative budget. Hosted CI pending.

- P10-05 / CORE / TYPE / FLOW: PRC06/07: reuse the same PID start-identity and non-zombie check after a failed signal, preserving the second observation and avoiding duplicated process identity rules. Existing descendant termination tests retained; Linux race qualification remains open. Hosted CI pending.

- P10-06 / CORE / TYPE / FLOW: PRC05/FS05: check absolute job deadline at actual pipe write, including when allocation or previous partial writes consumed the allowance before timer dispatch. Retire worker on expiry; do not claim rollback of fully transmitted operations. Regression invokes write boundary after expiry with pending job. Hosted CI pending.

- P01-13 / EXEC-02 / EXEC-03: reconcile current phase, candidate, optimization and exact predecessor workflow evidence with ten remediation/implementation commits. No closed phase inferred from partial review. Hosted CI remains mandatory.

- P10-05a / FLOW-02 / CORE / EXEC-02: PRC07/FLOW-02: restore explicit second procfs sample after failed signal; PHPStan inferred repeated matches call is always true, but actual external process state can change. Preserve PID start identity and zombie checks without suppression; existing descendant regressions retained. Hosted CI pending.

- P12-04 / FLOW-02 / CORE / EXEC-02: RUN12/SEC13: failed registration must not retain the name or callback with no timer; retry regression using injected host rejection. Hosted CI pending.

- P12-05 / FLOW-02 / CORE / EXEC-02: RUN12/HST05: same-loop attachment retries partial admission; schedule skips live handles. Regression injects second timer rejection. Hosted CI pending.

- P15-03 / CORE / TYPE / EXEC-02: OBS06/OBS10: saturate externally supplied network byte and pressure increments at PHP_INT_MAX rather than allowing typed integer overflow during request/connection teardown. Regression exercises cumulative overflow. Hosted CI pending.

- P15-04 / CORE / TYPE / EXEC-02: OBS08/OBS10: externally supplied error increments now saturate independently of request-failure totals. Regression validates cardinality and integer accounting at platform limit. Hosted CI pending.

- P12-06 / CORE / TYPE / EXEC-02: RUN07: at least one missed sampling window invalidates prior consecutive pressure votes. Allow normal timer jitter below two intervals; test gaps and fresh consecutive evidence. No operator override/cooldown changes. Hosted CI pending.

- P12-07 / CORE / MEM / EXEC-02: RUN12/SEC13: registration identity prevents a stale name-based handle from cancelling a replacement; one lightweight identity per registered task within existing 128-task limit. Also normalize P12-04 try separation. Hosted CI pending.

- P12-08 / CORE / MEM / EXEC-02: RUN12/SEC13: retain reentrant cancellation guard while permitting retry if underlying cancellation throws; successful and false completions remain idempotent. Regression covers failure, retry and terminal state. Hosted CI pending.

- P12-09 / CORE / MEM / EXEC-02: RUN07/RUN12: duplicate start or partial start retry must not overwrite live repeat handles. Existing timer remains owned and stop clears it. Regression starts coordinator twice. Hosted CI pending.

- P12-10 / CORE / FLOW / EXEC-02: RUN07/RUN09: a blocked supervisor sample must invalidate accumulated pressure rather than allowing an old vote to authorize a resize after reload or restart. Compute sample gap once and simplify missing-window checks. Regression isolates a blocked transition between otherwise contiguous observations. Hosted CI pending.

- P05-11 / CORE / FLOW / EXEC-02: COR05/COR09: regression qualifies existing collect-all behavior under reverse completion, deterministic spawn-order failure reporting and joined terminal tasks. No change to group exception contracts; full aggregation/fault matrix remains open. Hosted CI pending.

- P01-14 / EXEC-02 / EXEC-03: reconcile current phase, candidate and workflow evidence for eleven batches; retain all unverified qualification and blocked persistent file handle obligations. Hosted exact-head CI required.

- P12-10a / CORE / TYPE / EXEC-02: RUN07/FLOW-02: strict Psalm operand diagnostic corrected with float constant, no threshold change. Hosted CI pending.

- P12-04a / CORE / TYPE / EXEC-02: RUN12: propagate existing periodic admission failure contract to attachLoop/every PHPDoc; no public PHP signature change. Hosted CI pending.

- P12-09a / CORE / TYPE / EXEC-02: RUN07: eliminate both Psalm invalid return/NoValue findings by using a valid group fixture; test still checks duplicate timer ownership. Hosted CI pending.

- P13-02 / CORE / TYPE / EXEC-02: HST02/SEC01: align fromServer and fromGlobals positive bounds; cap the one-byte over-limit probe before addition, so PHP_INT_MAX cannot become float. Regression checks public normalization boundaries; live PHP input qualification remains. Hosted CI pending.

- P13-03 / CORE / TYPE / EXEC-02: HST02/HST06: HTTPS='0' no longer implies encrypted transport; preserve explicit host REQUEST_SCHEME fallback without trusting forwarding headers. Regression checks flag variants. Hosted CI pending.

- P13-04 / CORE / TYPE / EXEC-02: HST04/HTS04: short final RoadRunner chunk previously mutated body accounting before rejection, poisoning valid retry. Validate exact remaining length before updating; regression retries valid terminal body. Hosted CI pending.

- P13-05 / CORE / TYPE / EXEC-02: HST02/HST04/TYPE: compare chunk against remaining declared length rather than potentially overflowing addition in both hosted response writers. Existing length and limit regressions retained. No change to error precedence. Hosted CI pending.

- P13-06 / CORE / TYPE / EXEC-02: HST07: preserve distinct raw host keys until HeaderField performs canonical case normalization; avoid silent overwrite of earlier values for case-variant names. Existing host request regression checks multiplicity and order. Hosted CI pending.

- P13-07 / CORE / TYPE / EXEC-02: HST07: preserve explicit empty query delimiter in absolute request target normalization, distinguishing /rr? from /rr. Extend host normalization regression with absent and empty query cases. Hosted CI pending.

- P13-08 / CORE / TYPE / EXEC-02: HST02/HST06: reject out-of-range numeric ports in trusted host socket metadata and retain bare address fallback; valid upper endpoint still normalized. No forwarded-address trust added. Hosted CI pending.

- P13-04a / HST04 / STRUCT-01 / CORE: consolidate final pending-byte and already-written Content-Length validation in existing RoadRunner assertion owner. Preserve pre-accounting validation and earlier valid-retry regression; avoid duplicated length checks. Hosted CI pending.

- P01-15 / EXEC-02 / EXEC-03: reconcile host and supervisor candidate/phase evidence for eleven remediation/implementation commits; preserve pending real-host, independent, and performance qualification and persistent worker-handle blockers. Hosted exact-head CI required.

- P13-02a / CORE / TYPE / EXEC-02: HST02/FLOW-02: explicit nonnegative remaining capacity proves positive fread range and retains overflow-safe over-limit probe. Hosted CI pending.

- P12-04b / CORE / TYPE / EXEC-02: RUN12/FLOW-02: complete documented Throwable propagation through native stream/datagram attachment and background loop preparation, whose outer worker boundary already catches Throwable. Ledger only reviewed source changes. Hosted CI pending.

- P13-07a / CORE / TYPE / EXEC-02: HST07: fix Psalm MissingConstructor by constructing the URI fixture with its input; preserve all parameterized assertions. Hosted CI pending.

- P05-12 / CORE / TYPE / EXEC-02: COR10/TYPE: reject exhausted monotonic waiter IDs before increment for semaphore, mutex and channel; prevent typed integer overflow and stale waiter aliasing. Regression injects exhausted semaphore/channel IDs without admitting waiters. Hosted CI pending.

- P05-13 / CORE / TYPE / EXEC-02: COR10: regression qualifies queued permit ownership, cancellation skipping and FIFO handoff with no leaked permit or task. Backend fairness/profile still open. Hosted CI pending.

- P05-14 / CORE / TYPE / EXEC-02: COR10: qualify mutex ownership transfer, cancelled middle waiter skipping and release of final owner. Existing non-recursive mutex contract retained. Hosted CI pending.

- P12-11 / CORE / TYPE / EXEC-02: OBS07: keep allocator peak at least current, normalize negative injected observations, saturate completed request count. This is allocator accounting only, not RSS sampling or a process memory ceiling. Hosted CI pending.

- P05-15 / CORE / TYPE / EXEC-02: COR10/TYPE: reject exhausted barrier generation before increment and exhausted waiter ID before arrival mutation; final party need not allocate a waiter. Regression recovers a valid generation after rejected arrival and checks terminal generation exhaustion. Hosted CI pending.

- P05-16 / CORE / TYPE / EXEC-02: COR09/COR10: qualify channel close ownership, FIFO drain of null/false payloads and blocked sender rejection without promoting uncommitted data. Multi-channel select remains open. Hosted CI pending.

- P12-12 / CORE / FLOW / EXEC-02: RUN15/SEC13: bind before retaining loop/supervisor, roll back the socket and references on accept-watcher registration failure; regression injects host watcher rejection and retries same server. Unix pathname trust and concurrent hostile directory mutation assumptions unchanged. Hosted CI pending.

- P12-13 / CORE / FLOW / EXEC-02: RUN07/RUN09: stopping autoscale observations invalidates pressure votes while preserving cooldown; fresh consecutive evidence is required after timer restart. Extend existing blocked-generation regression to exercise a stop/start cycle. Hosted CI pending.

- P01-16 / EXEC-02 / EXEC-03: reconcile current candidate/phase evidence for eleven remediation, implementation and regression batches. Keep multi-channel selection, persistent filesystem handles, RSS/tree resource telemetry and all independent/performance qualification obligations open. Fresh exact-head hosted CI required.

- P05-13a / FLOW-02 / EXEC-02: COR10: void task awaits are expressed as statement-bodied callbacks rather than returning void as mixed; three PHPStan findings corrected, original exception checks preserved. Hosted CI pending.

- P12-12a / FLOW-02 / EXEC-02: RUN15: document rethrown host registration failure; Supervisor::runStarted already declares Throwable. No suppression. Hosted CI pending.

- P11-03 / CORE / TYPE / MEM / EXEC-02: FS03: additive readChunks callback API with 64 MiB operation ceiling, 1 MiB maximum individual chunk, explicit offsets, single awaited worker job, unchanged absolute deadline; consumer may suspend. Path reopens per chunk; not a stable snapshot or persistent handle. Hosted CI pending.

- P11-04 / CORE / TYPE / MEM / EXEC-02: FS03: additive iterable writeChunks with total range validation and nonempty binary chunks bounded by remaining budget and per-operation ceiling. One awaited write at a time; no truncation, durability or rollback promised. Hosted CI pending.

- P11-05 / CORE / TYPE / MEM / EXEC-02: FS03/FS04: reuse scoped file transfer constants in the socket transfer facade, preserving existing public numeric values and stricter 16 KiB network chunk ceiling. Network pressure-aware reads remain distinct. Hosted CI pending.

- P11-06 / CORE / TYPE / MEM / EXEC-02: FS03/FS06: zero ranges are no-ops and invalid range, chunk size, empty/non-string and over-budget inputs never submit IPC. Annotate generator fixture's key/value types. Hosted CI pending.

- P11-07 / CORE / TYPE / MEM / EXEC-02: FS03/FS05: EOF returns actual bytes, consumer exception propagates without another read or orphaned job. Regression checks exact submission delta and idle executor. Hosted CI pending.

- P11-08 / CORE / TYPE / EXEC-02: FS03/FS05/FS06: verify first chunk commits, oversized next chunk is never submitted and untouched bytes remain unchanged. This explicitly tests partial failure rather than asserting rollback. Hosted CI pending.

- P11-09 / CORE / TYPE / EXEC-02: FS05/COR04: check scope cancellation and absolute caller deadline before each actual chunk dispatch; expired operations avoid even queue admission. User producer/consumer callback execution remains cooperative, not forcibly interrupted. Hosted CI pending.

- P18-02 / CORE / TYPE / EXEC-02: P18/FS03/FS04: document new additive APIs, chunk and transfer ceilings, partial failure, no-op semantics, borrowed executor, cooperative deadline boundaries and distinct stable-file composition. Dedicated alias-safe copy remains open rather than asserting unsafe pathname identity. Hosted CI pending.

- P11-10 / FS04 / CORE / EXEC-02: qualify composed streaming copy for two test-owned distinct stable files, exact hash and byte parity, four sequential reads/four writes and terminal job/watcher cleanup. No dedicated copy API or alias-safe worker handle claim. Hosted CI pending.

- P01-17 / EXEC-02 / EXEC-03: reconcile current candidate/phase evidence for eleven batches; mark path-based FS03 implementation pending hosted verification, preserve FS04 alias-safe and FS01/02 persistent-handle blockers. No independent or performance qualification inferred.

- P11-05a / COMPAT / FLOW-02: restore exact existing public network transfer constant declarations and reference them from the newly added ScopedFiles constants instead. ScopedFileTransfer source matches 3.1 byte-for-byte, remove its source-only ledger entry. User authorizes worker sanitizer fingerprint-only refresh for audited persistent handle implementation; retain dependency declarations and gate scope. Hosted CI pending.

- P11-11 / FS01/02/07/09 / SEC / DATA / CONFIG / OPS: authorized worker protocol and fingerprint-only change. Add one worker-local regular-file session, explicit read/write mode enforcement, bounded seek/read/write, descriptor stat and native flush/fsync, forbid unrelated requests while reserved, reuse bounded write/flush logic. Existing guardFilePath remains the sole path sanitizer; session open uses the same wrapper/root/symlink/permission and pre-open file-kind checks plus post-open fstat. Existing operator-controlled-directory TOCTOU limitation persists. No new taint directives or policy scope; exactly four existing SHA-256 entries refreshed from 865e810e80287aea2f88e9d3660075f63de88781b138f6b4a01af92206ee7548 to ccff4ab62d5d9096fa6666a31f43f7ba2f95de26b4df270ae215ba5103f80a18; previous hash independently reproduced from fetched bytes. require/require-dev/suggest unchanged. Parent affinity/handle API and adversarial tests still required; do not expose the internal protocol until those are implemented. Hosted CI pending.

- P11-12 / FS02/05/06/10 / CORE / OPS / MEM: executor exclusive worker reservation and monotonic generation affinity. Internal open/session/release methods use the same authenticated admission and byte budgets; ordinary submit cannot request session opcodes. One outstanding job per handle; reservations bounded by configured worker count; bounded FIFO scan prevents an ordinary queued job blocking pinned operations. Successful open publishes parent-assigned worker ID only; callback failure retires reservation. Retirement invalidates handle generation, settles queued/active session work and releases descriptor via subprocess termination. Explicit close currently uses existing synchronous process retirement; no nonblocking reaping claim. Holding all worker slots can delay ordinary jobs; applications must close handles, capacity admission remains bounded. API/qualification next; hosted CI pending.

- P11-13 / FS01/02/05/06/07 / COMPAT / CORE / OPS: implement AsyncFileOperationsInterface::open in AsyncFileSystem and concrete generation-bound AsyncFileHandle with read/write/stat/close and additive flush(durable: true) native fsync. Preserve existing facade method signatures; mode and bounded offset validated before admission, worker repeats checks; close invalidates only its generation, best-effort destructor and executor shutdown are fallback cleanup. No directory sync or crash-atomic replacement claim. New source type and changed interface documentation enumerated in historical ledger. Hosted verification and real session regression suite pending.

- P11-14 / CORE / OPS / EXEC-02: FS01/02/06/07/10: real worker regression covers read/write/stat/fsync, binary offset parity, one outstanding operation, bounded reserved-worker count, idempotent close and pinned work progressing ahead of an ordinary blocked job. All watchers must release. No test pass inferred. Hosted CI pending.

- P11-15 / CORE / OPS / EXEC-02: FS02/05: close a pending write before transmission, observe exactly one cancelled completion and unchanged bytes; retired generation cannot operate or close replacement. Test also verifies read-only mode rejects writing. Hosted CI pending.

- P11-16 / CORE / OPS / EXEC-02: FS02/09: open descriptor remains bound to original inode after independent worker renames and recreates the pathname. This qualifies stable identity after open, not race-free pre-open path resolution. Hosted CI pending.

- P11-17 / CORE / OPS / EXEC-02: SEC/FS09: extend the existing two fingerprint-pinned security regression files with session open rejection for off-root paths, symlinks and FIFOs; preserve outside file and cleanup. No sanitizer rule or fingerprint changed by tests. Hosted CI pending.

- P11-18 / FS09 / SEC / DATA / CONFIG: use canonical bounded Base64 for facade path/root/from/to arguments (arbitrary Unix filename bytes), retain legacy plain JSON path transport for direct executor callers; reject ambiguous, oversized or noncanonical encodings before existing single path guard. Decoding never bypasses wrapper/NUL/root/symlink/permission checks. Refresh stat cache before special-file guard; select actual write-only nontruncating mode for WRITE handles. Exactly four existing worker SHA-256 fingerprints updated ccff4ab62d5d9096fa6666a31f43f7ba2f95de26b4df270ae215ba5103f80a18 -> 966cd88b951ed461f84c0e21fa79594f849a6cd13d5c925c7643faca7ae2da1e, no other Composer change. Regression qualification next; TOCTOU before fopen remains explicitly unsupported. Hosted CI pending.

- P11-19 / FS09 / SEC / EXEC-02: actual worker regression covers invalid UTF-8 bytes in a canonical restricted root and filename, path write/rename and persistent open/read parity, malformed/oversized/ambiguous encoded fields, wrapper/NUL checks after decoding and unchanged fixture. Existing direct raw JSON invalid UTF-8 rejection remains intentional. Hosted CI pending.

- P11-20 / FS04/09/10 / SEC / DATA / MEM: additive AsyncFileSystem::copy with <=64 MiB source/destination range on one worker, independent offsets and bounded response count. Open both regular-file endpoints through existing path/mode guard; compare descriptor dev/ino before any write and refuse unavailable identity or same-file aliases. Use native bounded stream_copy_to_stream without data IPC, preserve destination bytes outside range; no truncation, source snapshot, cancellation rollback, atomicity or directory durability promise. Zero-length copy performs no filesystem syscall. Review same-directory/root assumptions and refresh exactly four worker fingerprints 966cd88b951ed461f84c0e21fa79594f849a6cd13d5c925c7643faca7ae2da1e -> 52a4ea0dc2fe52b9f721260f671edcc9b75944056e5134001cb489530c17846e; declarations and remaining policy unchanged. Tests and performance evidence pending.

- P11-21 / CORE / OPS / EXEC-02: FS04/09/10: real one-job bounded copy with independent offsets, binary and untouched range parity; same path, hard-link and unrestricted symlink aliases rejected before mutation. Four submissions for one valid and three rejected operations; no IPC chunk data or measured performance claim. Hosted CI pending.

- P10-07 / CORE / OPS / EXEC-02: PRC05/FS05: absolute deadline checked before worker response is delivered, including open completion. Retire worker on late result so unpublished file-session descriptors cannot survive a timed-out open. Already applied mutation may remain; no rollback promise. Hosted CI pending.

- P11-22 / FS08/09 / SEC / DATA / OPS: opt-in <=1 MiB AsyncFileSystem::replace stages a randomly named exclusive owner-only file in the same guarded directory, restores worker umask, completes buffered write and optional file fsync, rechecks target regular-file/same-device and staged descriptor identity, then publishes via host rename without explicit copy/delete fallback. Ordinary failure removes only the matching stage; new file mode is owner-only and original metadata is not preserved. Explicit limitations: operator-controlled directory and native filesystem rename semantics required; killed worker can leave private stage or unknown publication outcome; no directory fsync/crash-durable guarantee. Refactor session creation to return typed descriptor record for copy endpoints. Exactly four authorized fingerprints 52a4ea0dc2fe52b9f721260f671edcc9b75944056e5134001cb489530c17846e -> daf0af7eafd003cc850cf66e22acf624ba77a7990cc71982213435accc45ee8e; no dependency/policy scope change. Tests and independent qualification pending.

- P11-23 / FS08/09 / SEC / DATA / EXEC-02: real worker regressions for optional native file fsync before replacement, owner-only publication, old hard-link identity/content, no leftover stage on success, symlink rejection and preadmission oversized payload rejection. These tests do not prove concurrent hostile-directory resistance or cancellation/crash recovery; exact-head hosted CI pending.

- P18-03 / COMPAT / OPS / EXEC-02: synchronize async file I/O, filesystem handbook, feature table and host compatibility matrix with implemented persistent handle, lossless path, descriptor copy, native sync and bounded replacement contracts. Document reserved-worker capacity, single pending operation, explicit ownership, synchronous retirement and forced-cancellation staging/unknown-publication limitations. Do not advertise crash durability or real-host/performance certification. Hosted CI pending.

- P01-18 / EXEC-02 / EXEC-03: reconcile P10/P11/P18, FS01–10, PRC05/11, SEC12/13 and optimization evidence with sixteen batches; former manifest-policy blocker resolved by explicit maintainer approval and exact four fingerprint-only changes. Retain all exact-head CI, adverse path/worker failure, platform and resource/performance qualification obligations. No phase declared complete by inference.

- P11-24 / FLOW-02 / EXEC-02: remove statically guaranteed interface assertion from AsyncFileHandleTest; assert lazy zero-worker state instead. All behavioral handle assertions retained; interface contract already declared and covered by API contract tests. Hosted exact-head validation pending.

- P10-08 / PRC05 / FLOW-02 / STRUCT / EXEC-02: split IPC response handling at the decoded-result ownership boundary; recheck absolute deadline after decoding before publishing a handle or result. Existing error/retirement semantics retained; readWorker complexity finding addressed in source. Hosted exact-head validation pending.

- P11-25 / FLOW-02 / SEC12 / EXEC-02: flatten permission checks without changing parent search, leaf mode, read/write or unrestricted-root conditions. Reproduced old worker fingerprint and refreshed exactly four previously authorized fingerprints daf0af7eafd003cc850cf66e22acf624ba77a7990cc71982213435accc45ee8e -> e9ce13fe9e354d49b3eada36212dcdc03f15f348343544fa9a3dad39925435a4; no package declarations, detector thresholds or taint scope changes. Hosted exact-head validation pending.

- P10-09 / FLOW-02 / STRUCT / PRC04: consolidate existing private worker selection and bounded FIFO dispatch alongside IPC assignment/retirement in ExecutorIpcTrait; ProcessExecutor retains admission, public API, cancellation and accounting. No new types or changed signatures; existing dispatch tests retained. Class complexity remediation requires hosted gate confirmation. Hosted exact-head validation pending.

- P10-08a / FLOW-02 / TYPE: exact 4a6e695 PHPStan assign.propertyType finding; require an existing worker record, update it as a complete shape instead of implicitly creating a partial record. Hosted exact-head validation pending.

- P10-10 / PRC04/12 / OPS / FLOW-02: prevent stale onDrained callbacks closing an executor after a cancellation callback or subsequent caller admits more work. Regression exercises registration while idle followed by admission. Addresses likely AsyncFileHandleTest replacement-generation failure; CI log ended before assertion detail. Hosted exact-head validation pending.

- P11-26 / FS05 / OPS / FLOW-02: seven standalone ScopedFiles fixtures register executor shutdown before driving the reactor, consistent with the original fixture. Persistent pipe watchers otherwise prevent Loop::run returning, explaining 900-second QA stall after ScopedFileTransferTest. Production borrowed-owner semantics unchanged. Hosted exact-head validation pending.

- P18-04 / COMPAT / FLOW-02: add missing public method documentation on AsyncFileHandle::mode; retain source-wide PublicApiDocumentationTest unchanged. Hosted exact-head validation pending.

- P11-27 / FLOW-01: align ScopedFiles private methods with PHPForge Pint ordered_class_elements; no behavioral change. Hosted exact-head validation pending.

- P11-28 / FLOW-01: order AsyncFileHandle public operations and private helpers using PHPForge's alphabetic method policy. No signature changes. Hosted exact-head validation pending.

- P11-29 / FLOW-01: sort AsyncFileSystem constant declarations without changing names or values; no public signature or capability changes. Hosted exact-head validation pending.

- P10-11 / FLOW-01: apply declared alphabetical class-element policy to executor session and admission methods; retain ownership and API behavior. Hosted exact-head validation pending.

- P10-12 / FLOW-01: apply declared alphabetical class-element order and method separation to existing IPC trait; no dispatch or lifetime changes. Hosted exact-head validation pending.

- P08-10 / HTC03/06 / SEC01 / COMPAT: H1 connected exchange recognizes only exact HEAD for body suppression; standard GET/HEAD unchanged. Independent socket regression now exercises GET, head and Head response content and exact wire method. No broad retry classification claim. Hosted exact-head validation pending.

- P11-28a / FLOW-01: align empty multiline constructor braces with repository PER formatting; hosted Pint confirmation needed. Hosted exact-head validation pending.

- P11-30 / FLOW-01 / SEC12: insert the missing blank line before descriptor return in executor worker, byte-level whitespace-only change. Reproduced old worker fingerprint, update exactly four existing authorized fingerprints e9ce13fe9e354d49b3eada36212dcdc03f15f348343544fa9a3dad39925435a4 -> b1e3e3ce556fe1437540a4deb16b4dddcb874635c045a91c461e33646c0289e7. No policy or dependency change. Hosted exact-head validation pending.

- P01-19 / EXEC-02/03 / FLOW-02: reconcile twelve committed batches, current phase and candidate dispositions, exact predecessor CI failure evidence and frozen dependency declarations; no release gate inferred from skipped or pending runs.

- P11-31 / TYPE / SEC / FLOW-01: enforce positive worker generation at handle construction rather than oscillating empty-body formatting; actual executor generations start at one. Exact d23fe1c analysis all passed, sampled QA Pest passed, Pint sole reported failure. No policy changes. Hosted exact-head validation pending.

- P08-11 / HTC06/SEC01 / TYPE: distinguish transient peer EOF before a head and read/write/peer closure from protocol, policy, TLS-unverified EOF, timeout, cancellation and unclassified RuntimeException. Explicit type is a security boundary, internal, extends existing RuntimeException. Narrow automatic replay to known transport failures; generic errors intentionally terminal. Unit test preserves safe methods/budget/response exposure guards. Numeric dial classification and independent wire tests follow. Hosted exact-head validation pending.

- P06-08 / NET/HTC06 / TYPE/SEC: classify only known transient SO_ERROR outcomes; socket inspection, unknown errno, resource admission, TLS and address policy failures retain terminal errors. Preserve errno on errors and existing RuntimeException superclass. Immediate stream creation errors remain conservative terminal. Hosted exact-head validation pending.

- P06-09 / NET/OPS/SEC: numeric Dialer::connect and HappyEyeballsDialer::register now check the same process-owner invariant already required by cancellation, close and diagnostics. Reject inherited owners before new socket, DNS or race admission. Fork regression follows. Hosted exact-head validation pending.

- P06-10 / NET/CORE/OBS: token cancellation now propagates its actual reason at numeric and logical dial ownership boundaries; explicit cancel(id) remains HOST_CANCELLED. Regression covers pre-cancelled hostname request without DNS or timer leakage. Hosted exact-head validation pending.

- P06-11 / NET/PRC05 / CORE: reject expired effective dial budget before DNS/timers, use checked monotonic deadline arithmetic and pass the absolute deadline into each child rather than just a rounded relative timeout. Expired candidate launch stops before socket admission. Regression covers expired hostname no-admission. Hosted exact-head validation pending.

- P08-12 / HTC06/SEC01 / EXEC-02: parser regression asserts explicitly transient empty response EOF versus unclassified terminal incomplete response head; no retry based on message matching. Hosted exact-head validation pending.

- P08-13 / HTC06/HTC13 / SEC01: extend existing independent TCP peer regression with ambiguous CL/TE and truncated-head cases, requiring one attempt, one failure callback, no leaked watchers and no published body. Original published-prefix test retained. Hosted exact-head validation pending.

- P06-12 / NET/TYPE/OPS: calculate relative duration from one sampled monotonic clock and schedule remaining time after conversion; settle overflow or timer-registration failure before DNS, avoiding stranded logical race admission. Regression uses finite but unrepresentable timeout. Hosted exact-head validation pending.

- P06-13 / NET/CORE/SEC: verify the absolute race deadline immediately before handing a winning socket to user code; discard late winners even if event-loop dispatch precedes timer callback. Existing candidate close cleanup retained; deterministic delayed-handoff regression outstanding. Hosted exact-head validation pending.

- P08-13a / TYPE / FLOW-02: use nullable expected single HTTP status instead of untyped array in independent peer regression; preserve no-status and one-status assertions. Hosted exact-head validation pending.

- P01-20 / EXEC-02/03: reconcile eleven implementation and test batches with current phase/candidate dispositions, exact predecessor green analysis and sampled Pest results, current pending hosted checks and unchanged manifest. No completed phase inferred.

- P08-14 / TYPE/STRUCT: resolve five Psalm InternalClass findings by placing retry policy tests within Infocyph Runwire Tests namespace; no visibility or suppression change. Hosted exact-head validation pending.

- P06-14 / TYPE/FLOW-01: document throwable from candidate abort, format checked timer initialization; resolves reported Psalm and Pint findings without swallowing cleanup errors. Hosted exact-head validation pending.

- P06-15 / P08-15 / FLOW-01: use actual observed connection close reason; remove unused observer argument without weakening PHPCS, fix exact Dialer blank-line finding. Hosted exact-head validation pending.

- P01-21 / EXEC-02/03: record exactly three observed source-changed network types and one internal transient exception addition from 6084b41 Source Audit. No removed or unexpected declaration changes; baseline and gate predicates unchanged. Hosted exact-head validation pending.

- P10-13 / PRC04 / STRUCT/FLOW-02: route both regular worker retirement and watcher-registration rollback through one process termination owner; no behavioral change yet. Hosted exact-head validation pending.

- P10-14 / PRC04/06/12 / PERF-01/OPS: active retirement closes pipes, signals the owned subprocess and polls terminal status on a single 10ms timer; proc_close runs only after exit in normal active dispatch. Retiring processes count toward maxWorkers, drain notification waits for reaping. Explicit close and failed timer-registration rollback retain synchronous cleanup, not a full nonblocking shutdown guarantee. No extra dependencies or public declarations intended. Hosted exact-head validation pending.

- P10-15 / PERF-01/OPS: re-pump only when a process slot is actually released; centralize timer-registration failure cleanup for initial and subsequent reap polls. Exceptional fallback remains synchronous and visible. Hosted exact-head validation pending.

- P10-16 / PRC06/12 / EXEC-02: exercise active cancellation, one-slot retirement, deferred replacement admission, ordered drain and no surviving timers or pipe watchers. Hosted execution pending. Hosted exact-head validation pending.

- P10-17 / PRC06/OPS: verify explicit shutdown still closes owned retiring handles and cancels reap timer when loop has stopped, avoiding a hidden requirement to restart it. Hosted exact-head validation pending.

- P10-16a / EXEC-02/TYPE: check dispatch within same reactor callback before the reaper timer can execute, avoiding a timing-sensitive generation assertion on loaded hosted runners. Hosted exact-head validation pending.

- P18-05 / PRC04/06 / OPS/COMPAT: document exact retirement capacity, callback/drain ordering, synchronous explicit close and exceptional rollback. No guarantee for uninterruptible OS processes. Hosted exact-head validation pending.

- P01-22 / EXEC-02/03: reconcile eleven committed remediation/implementation/regression/documentation batches, main phase and candidate status, exact CI findings and retirement limitations. All qualification remains open until hosted evidence.

- P10-18 / FS05 / EXEC-02: exact 67f0dd7 sampled QA failure expects zero timers after stopping before the asynchronous reap timer. Preserve cancellation exactly-once, watcher and final zero-timer assertions; stop only on executor drain. All three predecessor analysis lanes and four active supporting workflows passed. Hosted exact-head validation pending.

- P11-32 / FS02/05/SEC12: use monotonic non-reused open-job identifier as handle capability, map worker to session independently. Affinity remains worker-bound internally; stale session cannot reach another descriptor even if a healthy worker is reused. Existing internal parameter names retained for source compatibility. Retirement behavior unchanged until close acknowledgement protocol. Hosted exact-head validation pending.

- P11-33 / FS02/05/SEC12: authenticated private worker file_close protocol closes descriptor and clears session before successful acknowledgement; repeated/absent close rejected. Existing four authorized worker sanitizer fingerprints refreshed b1e3e3ce556fe1437540a4deb16b4dddcb874635c045a91c461e33646c0289e7 -> c00f7ad299da2c85cd702f946225268cb08f5a97d021976bd13c94f414402b8b, independently verified old bytes; no path sanitizer or dependency changes. Hosted verification pending; parent admission follows.

- P11-34 / FS02/05/OPT23/SEC12: idle close revokes logical session immediately, queues bounded authenticated file_close with two-second deadline, reserves worker until true acknowledgement; pending operations still retire their worker. Failed/expired/saturated cleanup retires rather than reusing uncertain descriptor. Zero closing marker never accepted as a capability; opening capacity excludes closing sessions but job/worker limits remain enforced. Hosted exact-head validation pending.

- P11-35 / COMPAT/OPS: distinguish logical handle closure from physical descriptor release and worker reuse, retaining void close signature, constructor parameter name and existing access operations. Hosted exact-head validation pending.

- P11-36 / FS02/05/SEC12: real persistent descriptors reopened on same subprocess, unique session identity verified; stale raw session submit/release cannot affect replacement descriptor. Hosted exact-head validation pending.

- P11-37 / FS05/PRC12: exercise maxQueue zero, occupied admission, close fallback retirement and ordinary work progressing on replacement generation without exceeding configured capacity. Hosted exact-head validation pending.

- P18-06 / FS02/05/OPS: replace stale unconditional termination and synchronous reaping description with actual session revocation, acknowledgement, fallback and drain boundaries. Hosted exact-head validation pending.

- P11-38 / FS05/PRC12/EXEC-02: exercise a genuinely paused worker, the bounded close acknowledgement deadline, asynchronous reaping and ordinary work on a replacement generation. No reuse before close success. Hosted exact-head validation pending.

- P11-39 / SEC12/FS05/STRUCT: isolate close response handling from normal/open response publication; require closing reservation and true response before releasing affinity. Invalid response retires immediately. Shared worker-job release preserves complete record shape. Clarify that request MAC authenticates commands, acknowledgement is correlated over the private pipe. Hosted exact-head validation pending.

- P01-23 / EXEC-02/03: reconcile ten committed remediation/implementation/test/docs batches, exact predecessor evidence, session/worker distinction, fingerprint-only verification and remaining limits. No completed phase inferred.

- P01-24 / EXEC-02/03: exact 7c76cd9 Security & Standards passed; Source Audit reported only AsyncFileHandleInterface source change (close lifecycle documentation), no declaration, added or removed type deltas. Record that exact reviewed source-only change without weakening gate. Hosted recheck pending.

- P06-16 / SEC/NET01: fix discovered AsyncDialer options reconstruction dropping public-IP address guard. Loopback rejection regression and reviewed source-only inventory update; no socket fallback or policy widening. Hosted exact-head validation pending.

- P08-16 / HTC06/CORE/SEC: one internal connection-phase composition owner combines earliest explicit deadline and both token deadlines, preserves first cancellation reason and unsubscribes linked observers on completion/admission rollback; single/no token avoids linked source allocation. Dial-specific controls end at connection handoff; request token/deadline continue in exchange. Exact source inventory reviewed. Hosted exact-head validation pending.

- P08-17 / HTC/CORE: route verified TLS H2 dial through same control composition as H1; protocol/peer policy stays unchanged, no new API signatures. Hosted exact-head validation pending.

- P08-18 / HTC/CORE: negotiated TLS path shares connection-phase cancellation/deadline composition; plaintext delegated H1 remains unchanged and avoids duplicate linking. Hosted exact-head validation pending.

- P06-17 / NET01/CORE/OPS: settle registration failure and release existing deadline timer and logical race capacity before DNS admission. Regression exhausts the documented 64-observer limit. Hosted exact-head validation pending.

- P08-19 / HTC/CORE/TYPE: one rollback owner unsubscribes the second observer and disposes the linked source whether observer registration or dial admission fails. Regression verifies caller observer budget and zero leaked DNS/race work. Hosted exact-head validation pending.

- P08-20 / HTC/CORE/EXEC-02: exercise expired request and dial deadline with direct H1, H2 and negotiated TLS, exactly one cancellation and zero DNS/socket/timer admission. Hosted exact-head validation pending.

- P08-21 / HTC/CORE/OPS: queued DNS cancellation by either distinct parent token retains reason and clears both subscriptions, pending races, workers and timers before any socket admission. Hosted exact-head validation pending.

- P08-22 / HTC06/EXEC-02: extend independent real TCP peer test to empty pre-head disconnect followed by successful second request; retain all terminal malformed and exposed response cases, exactly-once final callback and zero resource assertions. Hosted execution pending. Hosted exact-head validation pending.

- P18-07 / COMPAT/OPS/HTC: document shared request/dial cancellation ownership and deadline scope for H1, H2 and negotiated TLS, preserved scoped address guard, and explicit transient-only replay semantics. Hosted documentation recheck pending.

## 9. Open decisions and risks

- 4.2 is proposed additive target; any incompatible public ownership/host/protocol/coroutine/process contract, default or removal requires explicit 5.0 decision. No unrequested consumer dependency changes.
- Source and resource targets are planning budgets, not predictions. Do not fill source cap for its own sake. Performance/security/feature superiority remains unproven.
- 4.0.2 frozen certification not established by supplied release evidence; latest workflow history unavailable in initial review. P00 must retrieve actual artifacts and qualify pinned baseline, P17/P18 exact candidate.
- Experimental H2 multiplexer/outbound WS and proxy paths need independent evidence; no automatic promotion to stable. Native DNS, socket activation, compression, H2 WS, PTY, fsync and atomic replacement are capability/value gated. Unsupported safely documented path is valid disposition with approval; no new extensions or packages.
- Preserve Windows read-only pipe/direct-child limitations, nested TLS limitation, filesystem trust/TOCTOU, host cooperative cancellation and PHP allocator-vs-RSS distinction. External platform capability is not fixed by unsafe PHP emulation. Report unavailable tests honestly.
- No HTTP/3, QUIC, WebTransport or Workerman. No scope expansion into other Infocyph projects.
- PLAN-01 adds documentation only; no code/dependency/release changes. Implementation and runtime qualification remain pending.
