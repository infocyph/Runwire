# Native HTTP host fidelity

## B01 — Cookie and status fidelity

Foundation [Swoole control](https://github.com/infocyph/Foundation/actions/runs/47836675766/job/146689663900) and [OpenSwoole control](https://github.com/infocyph/Foundation/actions/runs/47836675766/job/146689663835) reproduce missing raw Cookie headers in both hosts and 419 becoming 200 on OpenSwoole with published Runwire 4.0.1 only. No Foundation or Webrick installation. Disable host cookie parsing; centralize nonempty status reasons across native and Swoole writers. Preserve raw bytes, numeric statuses and existing header validation. Add unit controls and real-host wire acceptance to the existing Swoole matrix. SEC/COMPAT/STRUCT/FLOW-02: source correction committed; original and expanded real-host wire regressions passed at 49e0590 (47843552759). No release or merge.

## B02 — Producer cancellation

Investigate independently for RoadRunner, FrankenPHP and Swoole. Do not claim support for remote disconnect notification without native evidence.

## B01.1 — Fidelity QA and migration inventory

- CORE-01 / COMPAT-01: preserve public signatures, numeric final statuses, cookie bytes and header validation. The original hosted Swoole/OpenSwoole matrix (run 47839277102) passed at 404439f.
- FLOW-02 / EXEC-02: reconcile the four reviewed changed source types in the 3.1-to-4.0 migration inventory without changing detector scope or declaration policy; correct formatting and assert the request method in the custom-status test.
- REQUEST / SEC: exercise percent-encoded, duplicate-name and empty cookie values on the real host, plus redirect and bodyless status. HTTP/2 cookie fidelity remains pending separate native qualification.
- STRUCT / PERF: reuse the existing status mapping; no new hot-path abstraction or per-request work in this batch.
- Evidence: source audit and expanded real-host regressions passed at 49e0590 (47843552807, 47843552759). Dynamic fake method review and analyzer failures remain open.
 
## B01.2 — Analyzer remediation

Initial baseline: PHPStan 29 and Psalm 13 findings per PHP 8.4/8.5/8.6 at 404439f. Closed at 3843019: all three analysis lanes and six QA lanes passed, zero open review threads (47860842396). Review actual initialization, typing, CLI trust boundaries, TLS ALPN metadata and executor delay bounds; retain all detectors. Verify same-toolchain base comparison where needed. No suppression or scope reduction.

## B02 qualification checklist

Verified at 3843019: independent host contracts, cancellation on observed transport operations, terminal state, exact cleanup, concurrent Swoole sibling isolation and repeated persistent-worker reuse (47860841400, 47860841544). Asynchronous notification while suspended without transport activity is explicitly not promised. Distinguish observed write failure from asynchronous remote disconnect. Reuse RequestContext and RequestFinalizer; no worker-wide cancellation for individual disconnects.

### B01.2a — Typed QA state and benchmark trust boundaries

FLOW-02 / TYPE-01: replace mixed by-reference independent HTTP/2 test state with typed test-local state; retain assertions and peer cleanup; type soak payload and bounds and validate CLI argument presence. SEC / REQUEST: reuse the existing approved local evidence-path validator at the comparative reader, test wrapper rejection, and use hash_equals for the WebSocket proof. Existing taint policy unchanged. No production-path changes. Precreate wire response evidence for legitimate empty responses. Hosted verification pending; remaining readonly initialization, TLS metadata, HPACK CLI validation, bounded executor delay and fake-method review are not closed.

### B01.2b — Follow-up type and lifecycle corrections

At 49e0590 seven of eight workflows passed; Security & Standards reported 17 PHPStan and 12 Psalm diagnostics on PHP 8.5, with Pint reporting one ordering issue. FLOW-02 / TYPE-01: correct fixture property ordering and exception-path cleanup, initialize the soak payload via its constructor, keep integer batch indices explicit, model extension-provided ALPN metadata, and directly exercise fake status behavior. OPS / COMPAT: initialize the HTTP/2 SETTINGS timer before control-frame transmission can synchronously close the transport; preserve all public signatures. Reconcile reviewed changed types in migration inventory. Hosted verification pending. Readonly callback ownership, HPACK CLI and executor delay findings still require further work.

### B01.2c — CLI and authenticated fixture delay

TYPE-01: CLI argv is a PHP-provided list of strings; retain arity and source/revision/iteration validation while removing redundant checks. SEC / OPS: keep the authenticated executor fixture delay in 0–2000 ms and use a monotonic deadline with fixed millisecond sleep quanta, so input never supplies a raw sleep duration. The delay is a fixture operation, not the normal executor path. Recompute existing reviewed sanitizer file digests only after checking old hashes; no escape added or expanded. Hosted verification pending; constructor ownership diagnostics remain open.

### B02.1 — Native Swoole-family disconnect evidence

REQUEST / OPS / EXEC-02: add a separate real-native control and TCP reset probe to the existing Swoole/OpenSwoole matrix. Capture native writability (if available), first and subsequent write results, end result or exception after the client received the first chunk and reset the connection. Require a successful connected control, confirmed first write and subsequent healthy request; do not preselect a disconnect result. This is native API qualification only, not proof of Runwire producer cancellation or HTTP/2 stream cancellation. RoadRunner and FrankenPHP independent qualification remains open. Hosted evidence pending.

### B01.2d — Explicit deferred constructor callback ownership

PHPStan 2.4.0 ClassPropertiesNode::getMethodsCalledFromConstructor traverses method-call nodes without distinguishing a deferred closure body from an executed constructor call; array callable nodes are excluded as references, which matches these constructor contracts. Reviewed ResponseScheduler, RequestStreamProcessor, ConnectionTimeouts and supervisor coordinator constructors: they retain callbacks, rather than executing the referenced owner operations during construction. Replace pre-initialization closure trampolines/first-class references with explicit bound method closures (no invocation, no wrapper per event, no readonly removal or rule/config change). The HTTP/2 SETTINGS startup additionally avoids scheduling a timer after synchronous close. Preserve current callback argument and return contracts; run existing native HTTP/2, portable, timeout and supervisor tests. FLOW-02 / STRUCT / OPS: exact-head hosted evidence pending; if diagnostics remain, reproduce and correct rather than suppress. Existing public signatures unchanged.

### B02.1a — Native probe compatibility

At 2a3d87e, both Swoole lanes passed: the connected control returned true for both writes and end; after TCP reset, isWritable still returned true, but second write and end returned false (run 47846108622). All three OpenSwoole lanes failed in the probe itself because strict native Coroutine::sleep accepts an integer on those builds. Use the shared integer-second contract; retain the wire reset, control and health assertions. Do not infer OpenSwoole disconnect behavior from Swoole. Exact-head evidence pending.

### B01.2e — Reconcile analyzer and Rector constraints

At 2a3d87e the 15 readonly diagnostics and previous security taints were absent; PHP 8.5 reported five PHPStan and two Psalm diagnostics, with all ordinary QA checks except Rector passing. Explicitly separate callable references from conversion to closures to retain the proven deferred-owner model without triggering Rector's literal callable rewrite. Type the PHP CLI argv boundary, iterate bounded soak batches without mixed loop counters, and arm the SETTINGS timer before the initial write so the registered close observer cancels it on synchronous failure. Update existing HPACK integrity hash; no detector changes. Hosted verification pending.

### B02.2 — Request-specific Swoole-family transport rejection

Hosted native evidence at 570d081 (47847672942): all five Swoole/OpenSwoole lanes passed; both families returned true from isWritable even after a reset, but false from subsequent write and end. No reliable asynchronous disconnect signal is established. Map native write/end rejection to existing TRANSPORT_CANCELLED, set the bound response terminal before notifying cancellation observers, release only that request, and return CLOSED without additional host writes. Header/status rejection still raises the existing error; unrelated callback exceptions are not reclassified. Add fake-host write/end controls, exactly-once terminal and cleanup checks, and unrelated-context isolation. The callback writer gains a trailing optional request context; existing calls remain valid, and the exact migration audit declaration is recorded. Live Runwire adapter and producer qualification still pending. No global cancellation or polling.

### B02.2a — Real Runwire cancellation regression

OPS / FLOW-02: extend the existing real-host wire test with a client that receives the first Runwire response chunk and resets the TCP connection. Verify CLOSED on the next write and end, TRANSPORT_CANCELLED, exactly one terminal callback and exactly one request completion; issue a sibling request and subsequent health check. Preserve all original fidelity cases. Document the precise observed-operation cancellation boundary, not asynchronous disconnect or HTTP/2 cancellation support. All five native probe lanes passed at 570d081; adapter verification pending at this head.

### B02.3a — RoadRunner and FrankenPHP real-host contract probes

FLOW-02 / OPS / REQUEST: the real Swoole-family adapter regression passed all five lanes at ec30125 (47848483004), with CLOSED, TRANSPORT_CANCELLED, exactly-once terminal/completion and healthy sibling/next request. The exact hosted RoadRunner install at ec30125 resolved roadrunner/http v4.2.1 and worker v3.8.2. HttpWorker::respond(string) sends a payload, while its generator path obtains a stream-mode worker and checks StreamStop; the current Runwire string writer does not own that protocol. Do not consume raw IPC frames or introduce a second relay owner on assumptions. Add a bounded connected control, TCP reset, per-worker evidence and subsequent normal-request control to each real RoadRunner/FrankenPHP lane. For FrankenPHP, observe native connection_aborted after flushing only within the fixture, restoring ignore_user_abort in finally. Record early-byte visibility separately from cancellation, including missing evidence after a worker restart. No production cancellation claim for either host pending actual evidence. Existing acceptance assertions retained.

### B01.2f — Constructor component factories and final QA corrections

At ec30125 PHPStan returned zero findings; Psalm reported one MissingThrowsDocblock in CallbackResponseWriter::write. Pint flagged a blank-line issue, and Rector still converted literal callable arrays despite separate bindings. Replace temporary arrays with small private static component factories accepting the typed owner; they create normal first-class deferred method references without invoking owner callbacks or weakening readonly properties. Constructor assignment order and dependency graph remain unchanged; there are no new callback wrappers or per-event operations. Fix response writer spacing and document observer exceptions. FLOW-02 / STRUCT / OPS: hosted QA pending; no suppression or analyzer configuration changes.

### B02.3b — Exact hosted disconnect evidence and fixture review

All six RoadRunner/FrankenPHP lanes passed at 5c90513 (47849320585). Each client observed the first response chunk before TCP reset. RoadRunner 3.0.1 with HTTP v4.2.1/worker v3.8.2 returned accepted for all IPC writes/end, no cancellation reason, completed the request and reused the worker. Its upstream generator path owns the stream-stop handshake; the string-push adapter does not. FrankenPHP returned accepted on writes/end but connection_aborted changed from 0 to 1 after the fixture flush in all three lanes; request completed because the fixture temporarily set ignore_user_abort. Record connection status immediately before the second flush as well, to establish whether flush is required and avoid unnecessary output flushing on the hot path. Do not claim either production cancellation path fixed. Correct fake Swoole failure controls to private readonly constructor state and add direct rejection tests for the bot-reported unused properties. Hosted recheck pending.

### B01.2g — Hosted probe QA

At bcfea0b all seven non-security workflows passed, including all native abort observations; PHPStan passed, Psalm reported five fixture-only errors, and Reference Integrity/PHPCS each reported one fixture issue. Move the shared probe to the existing PSR-4 test fixture namespace, use Composer dev autoload rather than dynamic includes, document thrown exceptions, and replace the blocking sleep with a bounded SelectLoop timer in the dedicated fixture. No analyzer changes. FrankenPHP 8.4/8.5/8.6 observed connection_aborted=1 immediately after the second write, before any second flush (47850309133). No extra flush is necessary for that tested write path. Hosted verification pending.

### B02.4 — FrankenPHP request-owned abort handling

At bcfea0b all three hosted lanes showed connection_aborted=1 after the write itself, before the second flush. Bind the default FrankenPHP writer to its request context, check the native abort flag after output writes/end, close the output stream on observed abort, and reuse the existing CLOSED/TRANSPORT_CANCELLED path. Enable ignore_user_abort only around the default adapter request and restore the previous setting in finally; injected writers and FPM retain prior behavior. No forced flushing or background polling. The trailing optional factory context is source-compatible for existing callers; enumerate its signature in the migration audit. Remove fixture-owned ignore_user_abort and assert real same-worker cancellation, terminal write results and completion. Hosted verification pending.

### B02.3c — Independent RoadRunner generator stream-stop contract

Add an isolated second real RoadRunner process using the installed upstream HttpWorker generator API, not the Runwire string adapter. A connected control must yield all 20 chunks, unwind once and return. A TCP-reset client receives the first chunk before disconnect; capture the upstream StreamStoppedException, number of produced chunks, generator finally count, respond return and persistent-worker PID, and verify a subsequent healthy request. Upstream worker v3.8.2 uses stream-mode ping/pong for blocking relays (every five frames), so a single subsequent write cannot establish the signal. Record observed results without preselecting support. No raw IPC reading or new production bridge before evidence. Hosted qualification pending.

### B02.5a — Producer cancellation and source ownership

When a response operation rejects a chunk or end, preserve the request scope's cancellation exception before falling back to the ordinary write-failure exception. Successful transfer path unchanged; the existing finally still releases the source. Add write/end rejection tests through CallbackResponseWriter and a real CoroutineRuntime request scope; assert reason propagation, exact accepted chunks, closed writer and released source. No public signatures changed. Hosted verification pending.

### B01.2h — Hosted factory and fixture QA

At f21bc10 seven non-security workflows passed. PHPStan reported one complexity violation in the native writer factory; Psalm eight diagnostics (two driver throws and six fixture namespace boundaries); Pint reported the FrankenPHP construction layout. Extract the bounded native write operation, keep the abort test and stream close unchanged, declare exceptions and use a single-line factory call. Put live fixture entrypoints inside the library test namespace, rather than widening internal visibility. No suppressions or detector changes. All three FrankenPHP lanes passed production adapter cancellation at f21bc10 (47852972774), with CLOSED, TRANSPORT_CANCELLED and completion in the same worker. All three independent RoadRunner generator lanes produced exactly seven of twenty chunks before StreamStoppedException, unwound once, returned and reused the same worker; string push still accepted writes. Producer tests and final QA must be rechecked at the new head.

### B02.3d — Qualify RoadRunner push ownership using public stream API

Native generator stop was verified on all three PHP lanes at f21bc10. Independently qualify a push equivalent using a single stream-mode worker clone and its HttpWorker, with the same StreamStop lookup and empty Payload acknowledgement used upstream. No raw relay frames or second reader during an active stream. Require all connected chunks, early stop, one finally, same worker and a healthy next request, and repeat the push qualification after cancellation. This is a diagnostic-only batch; only promote the production session bridge if the pinned host proves this contract. Keep one-shot responses on the original path. Hosted evidence pending.

### B02.3e — RoadRunner production push-stream adapter

At 2b36c31 the PHP 8.4 and 8.6 real-host jobs verified the upstream push equivalent (six of twenty chunks before stop, repeated twice with the same worker and exact cleanup; run 47854437560). Promote the proven public stream-mode API: lazily allocate one native stream clone only on a non-final body write; reuse it until end or error; check StreamStop and acknowledge with the upstream empty payload before mapping confirmed stop to request cancellation. One-shot and unsupported/injected host paths retain the existing response operation. No raw relay reads, Fiber bridge or additional event loop. RoadRunnerResponseWriter accepts a trailing optional context and returns CLOSED on confirmed cancellation; existing session interface unchanged. Exact-head real adapter and QA verification still required. PHP 8.5 push qualification was running when this decision was made.

### B02.3f — RoadRunner adapter regression and capability boundary

Extend the real hosted fixture to twenty bounded chunks on RoadRunner (retain FrankenPHP two-chunk control), require the complete connected body, confirmed first chunk before reset, partial accepted chunk count, CLOSED on subsequent write/end, TRANSPORT_CANCELLED, terminal notification, request completion and same worker after disconnect. Add fake-session write/end cancellation cases and document blocking-relay handshake limitations and one-shot compatibility. Hosted verification pending.

### B02.5b — Contain finalized producer disconnects at the host boundary

The application lifecycle deliberately propagates request failures after cleanup. A cancellation checkpoint can therefore throw after a writer has already acknowledged an actual disconnect. Contain only CancelledException with TRANSPORT_CANCELLED matching the completed context and a terminal writer at the RuntimeApplication host boundary. Preserve unconfirmed exceptions, reset failures and native ApplicationLifecycle behavior. Add next-request recovery and negative tests; real hosted producer fixture now throws the cancellation checkpoint exception after recording the CLOSED operation and must still complete and reuse the worker. No new public signatures or suppressions. Hosted verification pending.

### B01.2i — Exact source addition inventory

The source audit at 24840ae reported no unexpected removed/changed declarations but failed its historical zero-addition check, because the new internal RoadRunnerStream state owner is a single intentional addition. Enumerate precisely that type and require exact equality of the addition inventory and count, retaining rejection of every unreviewed addition/removal/change. Keep RoadRunnerSession readonly and avoid folding mutable stream state into its existing immutable dependency owner. All three native push qualification lanes subsequently passed at 2b36c31 (47854437560). Hosted source audit pending at the new head.

### B01.2j — Final host adapter QA findings

At 25ec218 all seven non-security workflows passed (including Source Audit and all nine real-host acceptance lanes). PHPStan reported one class-string issue, Psalm seven type/throws/internal-boundary issues, Pest one documentation test (three undocumented internal stream methods; 1088 tests passed), and Pint four files. Validate optional host interface/class existence before dynamic reflection, declare propagated exceptions, use public request construction in tests, document the new internal owner methods, and normalize formatting/order. No detector scope changes. All three real RoadRunner adapters stopped after six of twenty chunks, returned CLOSED, propagated a cancellation checkpoint, completed once and retained the worker; all three FrankenPHP lanes also passed. Exact-head QA pending.

### B02.5c — Exact callback counts and repeated production disconnects

At 25ec218 all RoadRunner and FrankenPHP production cancellation lanes passed. Strengthen evidence from boolean/assigned markers to measured terminal and completion callback counts, and repeat the complete connected/disconnected sequence on the same persistent worker. Swoole-family wire regression also exercises the real cancellation checkpoint after recording CLOSED outcomes. Keep the existing sibling and next-request controls. This closes a test-evidence gap; no production behavior or quality gates changed. Hosted verification pending.

### B01.2k — Final propagated host exception contract

At eea3cbd all seven non-security workflows passed; Security & Standards passed all six stable/lowest QA lanes (including Pest, Pint and Rector), all three benchmarks and clean install. The only remaining reported analyzer error on each of PHP 8.4/8.5/8.6 was MissingThrowsDocblock at RoadRunnerSession::respond calling RoadRunnerStream::respond. PHPStan passed. Declare the existing propagated Throwable contract without changing execution or swallowing errors. Hosted exact-head verification pending (run 47859058305 is the preceding evidence). The extended B02.5c real-host regressions passed on all supported lanes at eea3cbd (47859057496 and 47859057445). No suppression or gate changes.

## B03 — Scoped final engineering review

Reviewed the production delta from published 4.0.1 (`97b3be57f5d1c3f502cee685bc5ee8a9cc9a49cf`) to `3843019` against PHPForge's 13 sections. All eight routine workflows passed at that head; no unresolved review threads.

| Section | Review and evidence | Status |
| --- | --- | --- |
| Engineering scope | Cookie/status fidelity, observed transport cancellation and required QA corrections; no retired protocols restored. | Reviewed |
| Tooling and workflow | One batch per commit; all PHP 8.4–8.6 analysis and stable/lowest QA lanes green; existing detectors retained. | Verified |
| Performance | One new internal stream owner; reflection only on optional host creation/stop acknowledgement; dynamic host calls on streaming path. Native ordinary request path is not evidence of hosted-stream throughput. | B04 pending |
| Runtime compatibility | Source migration audit green; optional trailing context arguments preserve old callers; no session interface change; live host support matrix green. | Reviewed/verified |
| Types and control flow | PHPStan/Psalm zero; transport cancellation is distinct from ordinary errors and unconfirmed cancellation; reset failure remains fatal. | Verified |
| Structure | STRUCT-04: RoadRunnerStream owns a mutable upstream stream clone and stop handshake independently of readonly session dependencies; no new public extension contract. | Reviewed |
| Request processing | Raw cookies and custom final statuses preserved; terminal state and scope cancellation exercised in live probes. | Verified |
| Collections and memory | No unbounded queue added; transfer resource released in finally; repeated worker reuse verified; sustained memory growth remains a soak gate. | B05 pending |
| Security | Existing header validation and taint gates retained; local evidence path validator reused; no new trust bypass or cryptographic protocol change. | Reviewed/verified |
| Data/external services/cache | No DB or cache subsystem changes; RoadRunner IPC contract verified through upstream public API, not raw relay reads. | Reviewed |
| Events/logging/observability | Terminal and completion callbacks counted; no production per-chunk logging introduced. | Verified |
| Dependencies/config/loading | Optional hosts remain optional, dev fixtures excluded from archive, package/clean install gates green. | Verified |
| Runtime/deployment/operations | Request-local cancellation, same-worker recovery, no global disconnect cancellation; no publication or merge. | Verified; frozen release gate pending |

Review is limited to the remediation delta and its relevant contracts, not a new exhaustive audit of every source file. HTTP/2-specific hosted cookie normalization and disconnect without a subsequent transport checkpoint are not established by these HTTP/1 wire probes. Retain historical 3.1 API migration audit; use 4.0.1 for current performance regression qualification. B04/B05 require separate exact-candidate measurements before declaring release certification complete.

## B04 — Frozen performance comparator correction

The published 4.0.1 tag resolves to `97b3be57f5d1c3f502cee685bc5ee8a9cc9a49cf`. The existing certification workflow was still comparing to 3.1 with a 5% throughput budget; topology inventory identified an even older revision. Align the workflow, tests, topology inventory, documentation and comparator to 4.0.1, with 2% maximum median sustained RPS/RPM regression and existing strict <2.5% CV, correctness, p95/p99 and RSS gates. Use full five-pair 180-second A/A (both directions) followed by A/B on the same runner, with identical 30-second warmups and distinct pinned physical client/server cores. Preserve separate artifacts for A/A and A/B, and stop before A/B if calibration fails. Keep historical source migration comparisons unchanged. The 30-minute native soak, standalone consumers and PHPForge guard remain mandatory. These measurements certify the native HTTP/1 workload, not all hosted streaming throughput; no claim of host performance improvement without matching evidence. Hosted verification and frozen certification pending.

## B05 — Freeze and release evidence

README, feature inventory and host documentation now state the observed-operation cancellation boundary, including preserved PHP-FPM behavior. Certification metadata identifies all three standalone PHP consumer lanes and the topology preflight enforces both A/A and A/B modes and the 2% budget. Keep the existing remediation tracker until evidence is complete; the separate HTTP/3 future plan is not part of this release and remains QA-only, excluded from the production archive. No unrelated deletions or publication. Freeze the resulting candidate SHA, invoke the non-publishing Release Certification workflow, and require all exact-head routine CI and frozen evidence gates before final closure. Native HTTP/1 performance and soak measurements do not substitute for hosted-stream throughput studies; further host-specific performance evidence remains a separately scoped qualification if required. Status: certification not yet verified.

### B05.1 — Certification test type correction

At e18fbc3 the seven non-security routine workflows passed; PHPStan and Psalm each reported one issue at the new workflow ordering assertion (strpos may return false). Require both positions to be integers before asserting their order, preserving the missing-marker and ordering checks. No runtime, comparator, budget or workflow change. The frozen certification run 47863950562 passed source preflight and all three standalone consumer lanes; matched comparison, soak and release guard were still running at the time of this fix. Its artifacts remain tied to e18fbc3 and cannot certify this new SHA. Re-trigger frozen certification for the corrected candidate. Exact-head routine verification pending.
