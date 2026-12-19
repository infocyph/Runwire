# Runwire 5.0 — roadmap implementation and release qualification

Status: implementation in progress (P00).
Target: the next **major** release (5.0.0 proposed; confirm version from actual approved compatibility impact).
Branch: `feature/runwire-5.0` from `main`.
Frozen published comparator: [Runwire 4.2](https://github.com/infocyph/Runwire/releases/tag/4.2), commit `6c010c70601d0c9294f832cbee5905f19a393eea` (annotated tag resolves to the branch starting commit).
Authority: [public roadmap](../roadmap.rst), blob `30832a4ad1ce7d0bd0b03eda627298b3b6207616`; [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), read at blob `c1f68be02b22a4d3377b7be91f563b12e7f68955`. Recheck current governing instructions and record any material revision before implementation.

## Non-negotiable execution contract (read before every batch)

1. **Finish the task, then the next task.** Work dependency-first in rolling batches; aim for at least 10 fully independent tasks/commits per implementation window when feasible. One actionable implementation task = one scoped commit including its tests, affected docs and tracker update. No repeated partial work, filler commits, duplicate audits, speculative refactors, artificial task splitting, progress based on commit count, or sweeping edits to unrelated paths.
2. Read relevant source, callers, tests and governing rules before modifying. Record applicable rule ID + ruling, affected boundary, required evidence and status (EXEC-01/02/03). Resume from the first incomplete task; do not restart already completed audits without new evidence. For deterministic sweeps use bounded groups and review actual findings; do not count a touched file as a finished requirement.
3. Each task must have executable behavior or an auditable decision/evidence artifact; no placeholders, TODOs, mocked success in lieu of real verification, or false completion by documenting a missing feature. Record a concrete blocker, attempted remedy, owner/dependency, next action and evidence when blocked; work on independent tasks while waiting. No unapproved scope drops.
4. Update the corresponding checkbox and task evidence in the same implementation commit once source, tests and relevant docs are complete; identify hosted QA as pending at that revision until it actually finishes. A checked task denotes implemented scope, not automatically certified scope. Record workflow run URL, head SHA, results and reviewed limitations when available (next substantive commit or PR evidence); a failed task is not verified and must be corrected or explicitly reopened. Do not mark whole phases/gates green from a stale or pending run. Do not create tracker-only churn to compensate for an incomplete implementation. Final post-cleanup gates are evidenced in the PR, not artificial commits.
5. **GitHub Actions** for exact-head QA, analysis, benchmark, smoke and qualification evidence. Use `composer ic:ci` for local checks per the maintainer’s implementation guidance. Use the existing PHPForge workflows and repo fixtures. Linux lanes use `ubuntu-latest`; retain real-platform lanes only where needed. Cancel superseded work using workflow concurrency; avoid duplicate PR/push runs. Keep mandatory QA/analysis active. Defer broad expensive performance, independent platform/smoke and certification workers until relevant milestone/release candidate; use targeted opt-in evidence for material changes/promotions before declaring them verified. Never turn a fail into pass by weakening detectors, skipping essential test coverage or widening exclusions.
6. On each meaningful commit, inspect actual PR check state and review findings; resolve at root before advancing dependent work. Use `main` as the release base, maintain the feature branch, do not rewrite history or modify unrelated repositories. Keep the PR draft until release-ready and maintainer approval; no auto-merge, automatic release/tag/publish or change to main.
7. Follow PHPForge CORE-01 priority: correctness, security, authorization, data integrity and operational stability; explicit public/protocol contracts; specific domain rules; maximum sustainable successful RPM; then lower total complexity/cost. No weakened validation, ownership, cancellation, security or wire semantics for speed.
8. Keep scope **feature rich, safe, small, fast and scalable**. Do not add Composer packages or change the 4.2 dependency/extension floor without explicit approval. Existing native extension stays optional. Prefer direct, strict-typed, framework-agnostic PHP, bounded resources, minimal allocations and no unnecessary layers. Treat 3.5 MB as a review ceiling for production source, not a size goal; stay as far below as practical while meeting the roadmap. Measure production source and packaged artifact separately. Follow mandated protocol algorithms; use xxh128/xxh3 for suitable non-cryptographic hashes and SHA3-256 for suitable project-owned cryptographic digests, not where a standard or stronger security-specific algorithm dictates otherwise.
9. Do not assume 5.0 is faster because features are promoted. Establish and preserve 4.2-equivalent workload semantics; compare measured end-to-end correct throughput, including optional-feature cost. Never advertise fastest/most secure without relevant evidence and defined comparison scope.
10. No native HTTP/3, QUIC or WebTransport; no return to removed runtime stacks; no unrelated framework/application concerns, external consumer modifications or new extension requirements. A compatible 4.x hotfix/feature can be handled on its own maintenance path, not justification for scope drift in 5.0.

**First implementation batch (maintainer decision, 2026-12-19).** Develop and check P00 through P04 locally, then push the batch to draft PR #27. Run the 4.2 A/A calibration and exact-head hosted qualification after that push. This defers hosted evidence for P00-07/P00-09 and the P02–P04 qualification gates while local implementation proceeds. Keep performance budgets fixed before A/B, retain 4.2 behavior by default, and record promotion decisions and verification results before considering a release.

### Progress accounting

- Total: **125 unique tasks**, 14 phases. Current totals are in the master tracker.
- Count only unique task IDs; update per-phase and aggregate counts alongside substantial progress. Phase status is pending, active, implemented (QA pending), verified, blocked or approved scope disposition. An approved non-shipping disposition does not count as an implemented capability.
- Task entry evidence format: `ID | status | changed paths/decision | rule IDs | GitHub Actions run + tested SHA | limitations/blocker`. Attach links to PR checks/artifacts and specific tests, not vague "CI passed." For new failures add a scoped remediation entry linked to its owning ID, not a duplicate roadmap item. Keep unresolved issues visible; complete all release-blocking tasks before removing this temporary plan.
- Final two P13 gates are recorded in the PR/qualification artifact after removing this development-only plan (release certification intentionally rejects `docs/plans`). Archive tracker and explicit decisions in PR at the preceding cleanup commit; verify final exact SHA without reintroducing temporary files.

## Baseline and architectural direction

4.2 has real, tested opt-in implementations: bounded pull response exchanges on H1/H2, callback streaming, explicit outbound gzip, no-context-takeover WebSocket deflate, native inbound H2 RFC 8441, explicit Swoole-family coroutine DNS, validated Linux inherited TCP/Unix/UDP sockets, and native PTY (optional Linux NTS CLI extension + trusted helper). Outbound WS uses H1 today. Do not rebuild working features: consolidate selection/contract/ownership, implement genuine gaps and prove default promotion. The ordinary listener, portable worker DNS, uncompressed peers, raw representation and ordinary process I/O paths remain important.

| Roadmap item | Plan ownership | Target and promotion conditions |
| --- | --- | --- |
| Shared HTTP streaming/backpressure | P02 | Primary consistent body contract over native H1/H2 and supported hosts; bounded flow, demand, cancellation and terminal ownership. |
| Streaming HTTP compression | P03 | Policy-governed automatic negotiation and streaming where eligible; raw/identity opt-out; optional zlib and explicit resource/security budgets. |
| WebSocket compression | P04 | First-class negotiated policy with safe no-context-takeover and message limits; uncompressed peers always remain viable. |
| H2 extended CONNECT | P05 | First-class native inbound WS; evaluate and target actual qualified outbound RFC 8441. Preserve independent stream ownership, no implicit downgrade. |
| Native async DNS | P06 | Prefer verified native backend only in appropriate host context; bounded off-loop worker fallback, no global hooks or synchronous resolver fallback. |
| Inherited socket activation | P07 | First-class explicit service-manager integration; only validated, authorized adoption, never environment-triggered surprise bind/transfer. Portable creation retained. |
| Native PTY | P08 | First-class explicit terminal sessions on supported Linux native hosts; trusted executable, bounded I/O, resize, reaping and cancellation. Ordinary process modes remain. |

Public roadmap is directional, not a promise that all capabilities must become unconditional defaults. **All seven must receive a tested, auditable disposition**; the preferred path is completing/promoting all seven where safe. Outbound RFC 8441 in particular is an evaluation target on the public roadmap, not already implemented. If a feature cannot safely ship, maintain the existing proven alternative and record blocker, evidence, impact, migration and explicit maintainer decision. This plan authorizes planning, not an undisclosed breaking change. Retain contract checks and migration record for each approved incompatible change; consolidate old public paths instead of accumulating perpetual compatibility wrappers where removal is approved.

### Architecture: select once where valid, validate wherever necessary

- Immutable startup/runtime selection: PHP/SAPI/host and extension capabilities, verified backend, immutable validated options, listener and process policy. Scope backend instances and release resources with owner. Access explicit installed/selected/negotiated/unsupported distinctions; never assume installed means active.
- Connection/upgrade selection: wire protocol via verified ALPN/settings, TLS trust/destination, stream/connection budgets, negotiated coding/extension state, connection pool partition. Per-exchange/message policy remains where secrets, headers, peer settings, routing, ownership or caller intent can change.
- Hot data path: use previously validated immutable metadata, minimal direct operations, bounded chunks and queues, no repeated global feature probing or unnecessary adapters. Preserve validation at untrusted input, changing state and resource transfer boundaries. Optimize the algorithm, I/O, allocations and data movement; avoid unmeasured native rewrites or clever branching.
- Terminal path: one owner for every stream, task, slot, timer, reservation, native handle and child; deterministic completion/failure once. Failed cleanup retains bounded capacity/ownership for retry, not silent release or duplicate work. Unrelated streams, sessions and workers remain isolated.
- Preserve security invariants: fail closed for TLS/admission/unsupported explicitly required features, no cross-origin/tenant/trust reuse, no unsafe automatic compression of mixed secret/user-controlled payloads, no silent network access/descriptor adoption/terminal execution. Never equate lack of an extension with an unsafe downgrade.

### Acceptance protocol and evidence

**Baseline source anchors:** `src/Http/Client/`, `src/Http/Http1/`, `src/Http/Http2/`, `src/Http/Internal/`, `src/WebSocket/`, `src/Network/`, `src/Runtime/`, `src/Process/`, `src/Loop/`, `src/Coroutine/`, `src/Executor/`, `native/runwire_native/`, `runtime/`, `tests/`, `qa/native/`, `qa/reference/`, `qa/release-baseline/`, `tools/` and `benchmarks/`. Source-backed planning only; P00 will inventory actual APIs/files, not presume exact implementation classes.

`source-audit.yml` compares live declarations and dependency requirements with immutable 4.2. It checks the historical 3.1 migration against the frozen published tree. `release-certification.yml` and the other performance workflows must use the same 4.2 comparator and record exact candidate identities. Preserve historical evidence and required gate coverage using the existing workflows.

| Rule family | Ruling and minimum evidence (apply specific conditions; task-level ledger authoritative) |
| --- | --- |
| EXEC-01/02/03, CORE-01/02 | Authorized scope, contracts, source/caller review, measurable acceptance, exact SHA and error status; document unresolved evidence. |
| FLOW-01/02 and other applicable FLOW rules | Automate in repository GitHub Actions; fix root causes; no unjustified ignores, baselines, scope/threshold changes or false-green checks. |
| PERF-01–07, MEM-01–09 | Highest sustained successful RPM subject to bounded queues/resources, fair scheduling, stable memory, correct output and approved per-lane performance budgets; A/A and A/B with reproducible metrics. |
| COMPAT-01–05, TYPE-01/02, STRUCT-01–17 | Strict modern PHP, supported platforms, explicit contracts, minimal truthful interfaces and ownership, intentional migration, applicable PSR/PER; manifest/diff, tests and analyzer evidence. |
| REQUEST-01–05, DATA-01–07 | Bounded streaming/admission, no extra data transformations, validated state, correct retry/cache/destination policy and protocol peer tests where applicable. |
| SEC-01–10 | Trust boundary, secure configuration, input/limit verification, correct hash/crypto and safe secret handling; taint/static/native fault and adversarial tests. |
| OBS-01–04, CONFIG-01–06 | Bounded opt-in telemetry and sanitized errors, immutable scoped options, minimal dependency/autoload, stable reproducible build and optional capabilities. |
| OPS-01–12 | Host/runtime ownership, capacity, process cleanup, graceful/abrupt termination, production equivalence and immutable release evidence; real host and native qualification. |

**Performance measurement:** use existing benchmark infrastructure including `matched_release_certification.sh`, `comparative_evidence.php`, `regression_compare.php`, `release_topology_inventory.py`, `soak_resource_profile.php`, `opcache_footprint.php` and protocol/worker scenarios. Use pinned 4.2/candidate SHAs, same runner/hardware class, PHP version/SAPI/extension versions, dependency and OPcache settings, workers/concurrency, warmup, duration, traffic, peer/tool versions and deterministic validated payloads. Separate cold/startup from sustained warm; randomize/interleave paired repetitions where feasible, detect client bottleneck. A/A establishes noise first; A/B requires multiple trials (at least 3 valid pairs, add repetitions when noisy); report median, variation and raw data. Default critical-lane throughput regression limit 2% (PERF-07), calibration aim <=2.5% variance; if unstable, improve methodology/rerun, never hide noisy lanes or claim false precision. Freeze independently justified tail latency, error/timeout, peak/steady memory, queue growth (no progressive growth), descriptor/process/scheduler capacity and codec/DNS/native limits before A/B. Report successful RPM = validated successful RPS × 60; use correct messages/operations/sec and bytes/sec for non-HTTP scenarios, p50/p95/p99, error/timeout/invalid counts, worker utilization, CPU, memory slope, queues, FD/process counts and resource-retirement outcomes; mark irrelevant measures not applicable. No hardcoded universal performance claim or target percentage gain.

**Compatibility and release:** Keep existing 64-bit PHP ^8.4 + ext-filter hard requirements unless approved. Test supported PHP versions presently in CI plus qualified newer versions; do not imply unsupported platform parity. Optional native extension remains Linux NTS CLI with explicit helper/descriptor requirements. Test capability present/absent, required explicitly/disabled, unsupported or negotiation declined, cancellation/failure, resource saturation and independent peers. If PHPForge policy changes, reconcile rules rather than lower checks. Any approved public API removal/default change must have old→new contract, migration snippet, reason, affected callers/tests, security/operational caveats, API audit delta and rollback path. Do not use a major tag merely because an additive feature is production ready.

## Master tracker

| Phase | Scope | Implemented | Verified | Total | Status |
| --- | --- | ---: | ---: | ---: | --- |
| P00 | Rebaseline, inventory and release governance | 5 | 1 | 9 | Active |
| P01 | Architecture and public contract consolidation | 0 | 0 | 8 | Pending |
| P02 | Shared HTTP streaming and backpressure | 0 | 0 | 10 | Pending |
| P03 | Policy-driven streaming HTTP compression | 0 | 0 | 9 | Pending |
| P04 | First-class negotiated WebSocket compression | 0 | 0 | 8 | Pending |
| P05 | HTTP/2 extended CONNECT and WebSocket transport | 0 | 0 | 9 | Pending |
| P06 | Native asynchronous DNS preference | 0 | 0 | 8 | Pending |
| P07 | Inherited socket activation integration | 0 | 0 | 8 | Pending |
| P08 | Native PTY and terminal session management | 0 | 0 | 8 | Pending |
| P09 | Hot-path simplification and engineering sweep | 0 | 0 | 10 | Pending |
| P10 | Security, reliability and resource isolation | 0 | 0 | 10 | Pending |
| P11 | Protocol, platform and integration certification | 0 | 0 | 8 | Pending |
| P12 | Comparative performance and release resource qualification | 0 | 0 | 10 | Pending |
| P13 | Migration, documentation and release readiness | 0 | 0 | 10 | Pending |
| **Total** | | **5** | **1** | **125** | **Active** |

Dependency path: P00 → P01 → P02–P08 (P03/P04 use shared stream flow; P05 uses P02/P04; P06–P08 may advance independently once P01 is ready) → P09 → P10/P11 → P12 → P13. Apply security, documentation, source/analysis and applicable targeted evidence continuously, not only at the final phases. Within a phase work in dependency order unless proven independent. A phase gate checks already implemented results and completes any concrete missing qualification; does not reopen unrelated tasks.

## Task checklist
### P00 — Rebaseline, inventory and release governance

Before any behavior changes; foundation for every later phase.

- [x] **P00-01 — Freeze 4.2 and the candidate identity.** Record annotated tag target, dependency manifest, source tree and API manifest; prove the release baseline is immutable. Update versioned comparators and reject a mismatched SHA.
- [x] **P00-02 — Inventory seven roadmap capabilities.** Map 4.2 public APIs, configuration, all production entry points, native/host backends, tests and docs; classify true gaps versus already completed behavior. Record one disposition per current contract.
- [x] **P00-03 — Inventory cross-cutting runtime and dependencies.** Enumerate server, client, pool, event-loop, executor, filesystem, process, supervisor and telemetry boundaries; capture source bytes, shipped artifact bytes, PHP/C LOC, file counts, autoload/OPcache and runtime/test dependencies without changing them.
- [x] **P00-04 — Rebase source audit onto 4.2.** Update `.github/workflows/source-audit.yml` and API/dependency fixtures/tools from the 4.1.1 comparator to the pinned 4.2 release. Retain historical evidence; add fail-closed explicit approved-delta checks rather than blanket bypasses.
- [x] **P00-05 — Unify ordinary CI entry points.** Audit all workflows; keep required QA/analysis (including source/security/standards, tests, types and documentation), avoid duplicate feature-branch push + PR executions, use `ubuntu-latest` for Linux lanes and concurrency cancellation. Verify workflow triggers and exact head.
- [ ] **P00-06 — Prepare opt-in qualification automation.** Rebase `release-certification.yml`, release-candidate, calibration, optimization and native/reference jobs, 4.2.x candidate package fixtures and artifact metadata to the next release. Keep expensive runs manual/label-driven and pinned to full SHA; prevent stale results.
- [ ] **P00-07 — Establish benchmark calibration and acceptance budgets.** Reuse existing benchmark scripts and frozen 4.2 artifacts. Run representative hosted A/A after the P00–P04 batch is pushed (target stable variance <=2.5% for critical lanes; repeat or mark noisy lanes inconclusive). Freeze per-workload resource, latency, throughput and correctness budgets before A/B comparisons.
- [ ] **P00-08 — Define contract and security evidence ledger.** Map EXEC/CORE/PERF/COMPAT/TYPE/STRUCT/REQUEST/MEM/SEC/DATA/OBS/CONFIG/OPS and applicable FLOW rulings to task, evidence and disposition. Register migration/default decisions and reference peer/platform matrix. No unsupported assumptions.
- [ ] **P00-09 — P00 baseline gate.** Confirm pinned comparator, dependency freeze, capability coverage, QA/analysis jobs and calibrated measurement protocol; record GitHub Actions links and open baseline issues. Do not begin incompatible changes without approved design dispositions.

### P01 — Architecture and public contract consolidation

Depends on P00; define reusable contracts once, without speculative abstraction.

- [ ] **P01-01 — Inventory and choose primary streaming contract.** Design one explicit common body-flow/lifecycle contract applicable to inbound/outbound and H1/H2/host adapters; keep wire parsing and protocol ownership separate. Document sync vs async, demand, end/error/trailers, backpressure, deadline and cancellation semantics.
- [ ] **P01-02 — Define backend and capability selection semantics.** Decide startup-, runtime- or connection-scoped immutable choices; distinguish installed, verified, selected, negotiated and unavailable. Caller policy and per-peer negotiation remain live where required. Test explicit unsupported selection and host-owned runtime boundaries.
- [ ] **P01-03 — Consolidate overlapping public APIs by design.** Map public 4.2 types, methods, constructors, defaults, exceptions and config fields to retain/replace/remove. Require explicit owner approval of incompatible changes, migration examples and source audit allowlist; keep only genuinely useful interfaces.
- [ ] **P01-04 — Specify resource ownership model.** Create resource/owner/state table for requests, streams, connections, timers, tasks, queues, native handles and child groups; define exactly-once terminal operation, retryable retirement, failure order, reentrancy and isolation.
- [ ] **P01-05 — Specify resource and admission budgets.** Use explicit bounded reservation/release for bytes, items, time, descriptors, native jobs and work per turn; preserve hard protocol limits under adaptive scheduling. Test invalid/extreme configuration and exhaustion.
- [ ] **P01-06 — Choose policy resolution and trust boundaries.** Compile immutable validated config once per owning scope; preserve per-request authorization, destination/peer verification, negotiation and changing host conditions. Define policy precedence and explicit opt-outs without implicit network/discovery/exec.
- [ ] **P01-07 — Implement shared primitives with real consumers.** Adopt minimal common lifetime, admission/flow and capability primitives in at least two actual paths with tests; no generic middleware, duplicate wrapper layers or unbounded cache. Keep direct fast paths where equivalent.
- [ ] **P01-08 — Public API decision checkpoint.** Freeze intended API/config delta, error semantics, deployment support and compatibility impacts; verify all roadmap tasks have clear owners/dependencies and all breaking choices are explicitly approved. Unresolved decisions block only their dependent tasks.

### P02 — Shared HTTP streaming and backpressure

Roadmap capability 1; depends on P01. Existing anchors: `src/Http/Client/ClientPullExchange.php`, `ClientExchangeInterface`, `ClientBodySourceInterface`, `Internal/ClientReceiveFlow.php`, `src/Http/Internal/StreamingRequestBody.php`, native H1/H2 and host writers.

- [ ] **P02-01 — Implement common streaming body flow.** Replace competing primary pull/callback mechanics with one bounded contract (callback convenience only if justified). Specify readiness/demand, single-consumer ownership, chunk limits and EOF, error, cancellation/trailer completion. Test deterministic state transitions.
- [ ] **P02-02 — Integrate native H1 inbound request streaming.** Incremental framing, bounded body buffering, admission/Expect-Continue, pause/resume, early response/drain and pipelined request isolation. Test fragmented headers/body/chunking and premature close.
- [ ] **P02-03 — Integrate native H1 outbound request/response.** Unify pull and producer paths including uploads, informational responses, chunked/content-length/EOF framing and trailers. Test redirects/retries, replayability, stale pooled sockets, early response and transfer cancellation.
- [ ] **P02-04 — Integrate H2 inbound streaming.** Tie demand to stream and connection flow credit, preserve frame and stream fairness, enforce request/worker memory limits and retire isolated stream on failures. Test WINDOW_UPDATE, reset, GOAWAY, padding and stalled consumers.
- [ ] **P02-05 — Integrate H2 outbound streaming.** Apply shared body contract to multiplexed uploads/responses and pooled/direct exchanges; isolate session/stream ownership, credit return and terminal state. Verify independent peer interop and simultaneous stream cancellation.
- [ ] **P02-06 — Integrate hosted writers and adapters.** Honor FPM, FrankenPHP, RoadRunner, Swoole/OpenSwoole ownership and actual observed disconnect semantics; expose unsupported facilities explicitly; no fake asynchronous guarantee. Test raw headers, writer state and persistent request reset.
- [ ] **P02-07 — Unify deadlines and terminal settlement.** Reconcile total logical deadline, upload/read idle timeout, caller cancel, producer exceptions and cleanup failure; timer/observer detachment once, no unrelated-resource closure, no unbounded late callbacks.
- [ ] **P02-08 — Preserve content and retry semantics.** Ensure body single-use/replayable policy, headers/trailers, status/body prohibitions, transfer coding, representation metadata and redirect/security boundaries are correct; test body consumption at admission and across attempts.
- [ ] **P02-09 — Enforce bounded work and observable pressure.** Test high/low watermarks, queue and byte ceilings, slow producer/consumer, paused peers, no-progress cycles, cancellation and backpressure metrics; ensure disabled diagnostics cost negligible.
- [ ] **P02-10 — Streaming qualification.** Run deterministic unit/integration and independent H1/H2 fixtures; compare minimal, streamed, mixed, slow-peer and multiplexed paths to baseline including throughput/tails/memory. Remove redundant paths only after caller coverage and migration approval.

### P03 — Policy-driven streaming HTTP compression

Roadmap capability 2; depends on P02. Existing anchors: `ClientGzipUpload.php`, `ClientGzipResponse.php`, `ClientRequest`, response writers, ext-zlib.

- [ ] **P03-01 — Define content-coding policy and opt-out.** Resolve policy scope, supported coding(s), explicit identity/raw mode, minimum size/content type, eligibility and caller override. Preserve optional zlib; unsupported configured requirements fail clearly without silent semantic change.
- [ ] **P03-02 — Implement safe negotiation.** Parse/validate Accept-Encoding and Content-Encoding including q-values, identity and unacceptable representations; choose once per exchange. Test malformed/unsupported/duplicate headers, no common coding, cache `Vary` and route policy.
- [ ] **P03-03 — Integrate inbound decoding (only explicit authorized policy).** Stream request decoding through bounded body flow; enforce wire/decoded byte, expansion ratio, chunk and CPU/time limits before publication. Validate encoding and reject truncated/corrupt/unsupported inputs and unsafe state reuse.
- [ ] **P03-04 — Integrate outbound response encoding.** Stream eligible server responses respecting HEAD, 1xx/204/304, ranges, already encoded/opaque bodies, trailers, Content-Length, content validators and cache semantics; correct framing for H1/H2 and supported hosts.
- [ ] **P03-05 — Integrate client request encoding.** Reuse 4.2 bounded gzip encoder and readiness; preserve producer/trailer/terminal state, single-use upload, replay restrictions, correct content metadata and cancellation. Do not recode already encoded input implicitly.
- [ ] **P03-06 — Integrate client response decoding.** Apply negotiated, policy-selected decoding to shared body flow; retain access to validated wire metadata without misleading decoded length/validators. Preserve raw/identity opt-out, failure and redirect/pool settlement semantics.
- [ ] **P03-07 — Enforce security eligibility.** Never combine secrets and attacker-controlled content without a proven safe separation policy; default deny compression if eligibility cannot be established. Use bounded input slices and native context reservations; test mixed-secret, bomb, corrupt/truncated and expansion limits.
- [ ] **P03-08 — Qualify optional extension and failure modes.** Test zlib present/absent, explicit unsupported selection, allocation/initialization failure, cancellation mid-member, downstream failure and repeated cleanup; no process-global state or unsafe fallback.
- [ ] **P03-09 — Compression promotion gate.** Use independent gzip-compatible peers, small/large/compressible/incompressible payloads, slow consumer and mixed workloads. Measure bytes saved, CPU, sustained successful RPM, tail latency and peak memory; default enable only within proven policy and budgets.

### P04 — First-class negotiated WebSocket compression

Roadmap capability 3; depends on P01/P02. Existing anchors: `WebSocketOptions`, `WebSocketDeflate`, `WebSocketCompressionSelection`, `WebSocketSession`, `WebSocketClient`.

- [ ] **P04-01 — Define negotiation and message policy.** Retain safe RFC 7692 no-context-takeover baseline. Design per-session/per-message eligibility and explicit uncompressed/disabled path; do not invent support for other parameters without qualification.
- [ ] **P04-02 — Consolidate client/server offer and acceptance.** Validate extensions/parameters and reject unsolicited or incompatible response; preserve plain ws/wss peers, subprotocol, origin, auth and TLS checks. Resolve negotiated policy once at upgrade.
- [ ] **P04-03 — Integrate primary send path.** Allow appropriate policy-driven compressed sends for eligible messages, explicit raw sends and existing streaming needs without double compression; preserve fragmentation, RSV bits, masking and control frame rules.
- [ ] **P04-04 — Integrate bounded receive and decode.** Reuse per-message context, bounded native slices, wire/decoded bytes, decoded UTF-8 validation and cancellation; handle fragmented messages with interleaved control frames and invalid/truncated data.
- [ ] **P04-05 — Enforce session/worker budget and fairness.** Reserve/release compression resources and bounded work per turn; no unbounded compression queue, memory or context retention under many sessions/stalled peers; preserve backpressure and heartbeat/close scheduling.
- [ ] **P04-06 — Preserve compression security boundaries.** Deny unsafe secret + attacker-controlled message compression, retain no-context-takeover, test bombs, malicious fragmentation, invalid RSV/control and cancellation/cleanup under churn. Document when to disable.
- [ ] **P04-07 — Verify interoperability and optional fallback.** Run independent ws/wss clients and servers for negotiation, refusal, extension absent, fragmentation and errors; uncompressed remains supported. Cover native H1 and H2, and clearly report hosted unsupported paths.
- [ ] **P04-08 — Compression promotion gate.** Measure uncompressed no-regression and compressed workloads under high concurrency and slow peers; accept first-class policy only with bounded CPU/memory, independent-peer evidence and migration/opt-out.

### P05 — HTTP/2 extended CONNECT and WebSocket transport

Roadmap capability 4; depends on P02/P04. Existing anchors: `Http2WebSocketTransport`, `ExtendedConnectMetadata`, `WebSocketUpgrade`, H2 client session/multiplex/pool internals.

- [ ] **P05-01 — Complete protocol/design contract.** Specify RFC 8441 SETTINGS_ENABLE_CONNECT_PROTOCOL, pseudo-header and response semantics, TLS/ALPN and stream ownership. Separate ordinary CONNECT and WebSocket, no H3; approve outbound feasibility and safe fallback behavior before implementation.
- [ ] **P05-02 — Promote native inbound H2 upgrade.** Make eligible server support a first-class configured capability, preserving explicit allowed endpoints and authorization; advertise only when supported and policy permits. Validate pseudo-fields, origin/subprotocol, status 200 and forbidden H1-only headers.
- [ ] **P05-03 — Implement transport-level outbound H2 WebSocket capability.** If qualified by design, create RFC 8441 stream over verified H2 session with correct SETTINGS handshake and request/response negotiation, deadline and cancellation. Keep H1 path independent and explicitly selectable; no blind downgrade or duplicate network/auth work.
- [ ] **P05-04 — Integrate connection/session reuse safely.** Apply origin/tenant/trust/proxy/TLS pool partitions, peer capability and max streams/connection ceilings; prevent unauthorized coalescing and separate WebSocket stream lifetime from ordinary HTTP leases.
- [ ] **P05-05 — Integrate shared WebSocket message/framing flow.** Reuse H1/H2 session framing, wire/coding policy, state and callbacks while respecting protocol-required masking, close semantics and transport-specific flow-control rules. Test frame splitting across DATA, padding and partial writes.
- [ ] **P05-06 — Enforce independent H2 stream ownership.** Tie stream data to flow credit; forbid reset/close of multiplex siblings, handle END_STREAM/RST_STREAM/GOAWAY, drain and timeout. Test simultaneous WS + HTTP multiple streams, resets and parent transport failure.
- [ ] **P05-07 — Handle unsupported peers and failure paths.** Support explicit H1 choice and only policy-approved, safe fallback where negotiation allows; never silently broaden access, bypass verification or replay an unauthorized request. Document unsupported host adapters and negotiated capabilities.
- [ ] **P05-08 — Independent H2/WS interoperability.** Extend `qa/reference/websocket_h2_reference.*`, H2 reference peers and independent client/server fixtures; exercise actual outbound/inbound handshake, SETTINGS, compression or no compression, malformed/hostile cases and cancellation.
- [ ] **P05-09 — Transport promotion gate.** Verify RFC peer-compatible behavior and bounded stream/session resources with mixed traffic, high connection counts, slow readers and churn. If outbound is not safely feasible, record evidence, exact blocker and maintainer-approved scope; do not claim it shipped.

### P06 — Native asynchronous DNS preference

Roadmap capability 5; depends on P01. Existing anchors: `AsyncDnsResolver`, `SwooleDnsResolver`, `CachedDnsResolver`, `DnsResolverInterface`, `HappyEyeballsDialer`, `NativeSwooleDnsBackend`.

- [ ] **P06-01 — Specify resolver backend contract.** Record verified supported host context/coroutine requirements, cancellation vs native retirement, answer/error classification, timeouts and capacity. Define native preference only where verified; keep bounded workers elsewhere.
- [ ] **P06-02 — Implement owner-scoped resolver selection.** Select backend at trusted runtime/instance boundary, honor caller explicit resolver and opt-out, avoid per-query extension probe and competing loop ownership. Explicit unsupported configuration fails closed.
- [ ] **P06-03 — Harden native resolution lifecycle.** Retain per-lookup and global admission for outstanding A/AAAA native operations even after logical cancellation; release only on actual completion. Bound answers, operations, timers and callbacks; test stuck/late native calls and partial family failure.
- [ ] **P06-04 — Preserve nonblocking portable worker fallback.** Ensure no synchronous DNS in event-loop path and no per-query process explosion; share bounded executor capacity with safe retirement. Test absent extension, full queue, executor failure and host teardown.
- [ ] **P06-05 — Integrate bounded DNS cache/coalescing.** Preserve scoped cache ownership, TTL and negative-answer distinctions, eviction and waiter cancellation; retain limits and error semantics across backends. Do not infer authorization from cache results.
- [ ] **P06-06 — Integrate address and dial security.** Validate numeric candidates, address family, SSRF destination policy before connect and verified connected peer after dial; maintain original hostname/port TLS identity, redirects and proxy isolation.
- [ ] **P06-07 — Verify platform and fault parity.** Test Swoole and OpenSwoole with real native API, native portable/prefork/hosted modes, missing capabilities, DNS errors, IPv4/IPv6, shutdown, saturation and failure. No global hooks or false async fallback.
- [ ] **P06-08 — Resolver promotion gate.** Compare mixed DNS/dial/TLS workflows, cold lookup, cache hit and concurrency saturation against 4.2. Prefer qualified native backend where supported; keep observable backend and fail-safe alternative.

### P07 — Inherited socket activation integration

Roadmap capability 6; depends on P01. Existing anchors: `SocketActivation`, `Runtime::listenActivated`, `SocketCapabilityProbe`, native `runwire_native` and `qa/native/socket_activation.*`.

- [ ] **P07-01 — Define explicit activation configuration.** Expose service-manager lifecycle at runtime startup without automatically adopting environment descriptors. Specify manifest, enablement, supported OS/SAPI, capability diagnostics and portable explicit listener selection.
- [ ] **P07-02 — Validate provenance and descriptors.** Require correct PID, count, ordered canonical endpoint, socket type/protocol/listening state and no duplicates; enforce bounds, reject unexpected or mismatched claims. Validate IPv4/IPv6/Unix/UDP support as documented.
- [ ] **P07-03 — Consolidate adoption and transfer ownership.** Adopt only approved descriptors before fork or other owners; transfer each once, close-on-exec, close original/unclaimed handles independently, preserve error reporting and no descriptor leak on partial failure.
- [ ] **P07-04 — Integrate runtime listeners.** Unify direct/managed TCP/Unix/UDP attachment while preserving service-manager bind/unlink ownership; no silent rebind, unlink, plaintext downgrade or accidental network exposure. Test portable listener route when explicitly configured.
- [ ] **P07-05 — Integrate prefork lifecycle and shutdown.** Verify inherited handles across workers/reload/recycle/failure, retirement and exec boundaries; no duplicate accepts or ownership of service-manager lifecycle. Respect explicit platform limitations.
- [ ] **P07-06 — Verify native ABI/build and unsupported hosts.** Build optional extension with supported Linux NTS CLI PHP; verify ABI, capability probes and real external service-manager descriptors. Reject missing extension, unsupported SAPI/OS, invalid env and inherited TLS limitations without weakening TLS.
- [ ] **P07-07 — Bound operational diagnostics.** Expose selected descriptor mode, sanitized endpoint and owner/retirement outcomes without leaking sensitive topology or environment. Test startup failures, retry and close idempotency.
- [ ] **P07-08 — Socket activation promotion gate.** Run actual native descriptor/exec and external peer fixtures, pool/churn/worker and restart profiles; validate no descriptor leaks, no unauthorized adoption, documented supported manifest and portable creation preserved.

### P08 — Native PTY and terminal session management

Roadmap capability 7; depends on P01. Existing anchors: `TerminalOptions`, `ProcessRunner::startTerminal`, `ProcessControl`, `NativeTerminal`, native extension and `runwire_pty.c`.

- [ ] **P08-01 — Define terminal session contract.** Make terminal management explicit within process APIs; distinguish pipes, inherited stdio and native PTY, ownership, input/output, resize, exit result, EOF, cancellation, capability selection. Never allocate PTY for ordinary processes silently.
- [ ] **P08-02 — Validate trusted session executable and command.** Require operator-approved helper path and executable/argument/environment/working-directory policies; no implicit shell or untrusted terminal program discovery. Test unsupported/missing helper and partial startup failures.
- [ ] **P08-03 — Integrate native PTY launch and ownership.** Create/attach terminal only on supported host, own descriptor and direct process/session group; close unused ends, preserve native session invariants and no descriptor inheritance to unrelated exec.
- [ ] **P08-04 — Unify terminal input/output and backpressure.** Bound input queue, captured/streamed output, bytes/work per turn; retain documented merged stdout/stderr, line discipline and EOF semantics. Test slow readers/writers, overflow, control bytes and callback exceptions.
- [ ] **P08-05 — Implement resize and terminal controls.** Validate dimensions and authorized live-session operations, handle exit/resize/cancel races and failure, do not signal unrelated group or stale PID.
- [ ] **P08-06 — Integrate cancellation, timeout and reaping.** Guarantee bounded escalation, exact-once result, direct child/group ownership as supported, cleanup on disconnect/worker shutdown, no zombies or leaked descriptors. Separate process-result observation from retirement failures.
- [ ] **P08-07 — Verify platform, helper and process isolation.** Linux NTS CLI native build fixture, real independent terminal peer, dimensions/interactive input/output/EOF, terminal group behavior, churn, kill/exit and unavailable host; preserve ordinary pipes/inherited modes.
- [ ] **P08-08 — Terminal session promotion gate.** Measure start/resize/I/O/cancel/resource churn; require actual native-platform evidence, bounded cleanup and migration docs; unsupported capability is explicit and fails closed where no safe equivalent exists.

### P09 — Hot-path simplification and engineering sweep

Depends on implemented capabilities and P01 contract decisions; optimize proven hotspots, not code size for its own sake.

- [ ] **P09-01 — Remove approved superseded API paths.** Replace all internal consumers, test public replacement and behavior, remove old redundant classes/traits/options only on approved API delta ledger. Preserve supported capabilities and necessary compatibility semantics at wire boundaries.
- [ ] **P09-02 — Specialize immutable selection.** Hoist repeated extension/capability/config/policy selection to correct owner boundary; do not hoist dynamic peer negotiation, permission, trust or mutable resource verification. Compare repeated calls and mixed modes.
- [ ] **P09-03 — Reduce HTTP H1/H2 parsing and write overhead.** Profile incremental parsing, frame scheduling, HPACK, queue slicing, stream flow and flush batching; retain bounds, ordering and fairness. Optimize dominant measured costs, not speculative rewrite.
- [ ] **P09-04 — Reduce client/pool/DNS overhead.** Profile reusable versus new sessions, per-exchange allocations, lookup/partition keys, callbacks and deadlines. Retain TLS provenance, admission and tenant isolation.
- [ ] **P09-05 — Reduce coroutine/reactor/process/worker overhead.** Profile event dispatch, timers, runnable queues, cancellation, executor and supervision lifecycle; maintain fairness, resource limits, progressive retirement and failure semantics.
- [ ] **P09-06 — Reduce compression and native-boundary overhead.** Optimize bounded data movement, native call frequency and buffer ownership only where end-to-end evidence supports it. Keep optional extensions optional; avoid speculative C/Rust rewrite.
- [ ] **P09-07 — Audit hash choices and immutable lookup keys.** Use xxh128/xxh3 where non-cryptographic hashing is meaningful; SHA3-256 for project-owned cryptographic digests where suitable. Preserve required protocol/HMAC/legacy verification algorithms, secure random IDs and constant-time comparisons; no ad hoc crypto.
- [ ] **P09-08 — Apply PHPForge across production source.** Inventory all files by bounded ownership groups, review actionable rules and affected callers, root-cause fix actual findings, no blind transforms or blanket skip. Map rules and verified evidence per group without generating filler commits.
- [ ] **P09-09 — Measure package and runtime footprint.** Compare production src/native/runtime bytes, shipped artifact, files/LOC, class loading, OPcache, allocation/peak/steady memory to 4.2. Aim below 3.5 MB production source where feasible (not a target to fill); explain increases with capability or measured benefit, minimize all unnecessary code.
- [ ] **P09-10 — Optimization gate.** Profile and compare each material hot-path change against baseline and current candidate, reject ineffective or destabilizing optimizations, verify no contract/security loss. Retain reproducible evidence and rollback disposition.

### P10 — Security, reliability and resource isolation

Cross-cutting; security requirements apply from first change, not deferred to this phase.

- [ ] **P10-01 — Trust and admission audit.** Review every inbound/outbound/public/native boundary: normalize once at trust edges, destination validation, TLS, protocol negotiation, auth/config, data limits and explicit ownership. Fix valid security findings in reviewed scope.
- [ ] **P10-02 — HTTP protocol abuse/fuzz regression.** Extend deterministic H1/H2 adversarial framing, HPACK/header limits, smuggling ambiguity, stream/connection credit, malformed coding, hostile peers and partial writes; use independent peer tests and reproducible seeds.
- [ ] **P10-03 — WebSocket abuse/fuzz regression.** Verify extension negotiation, framing, decoded-size limits, masking, UTF-8, close/control, reentrant callbacks, cancellation and stream/connection isolation under hostile inputs.
- [ ] **P10-04 — Network isolation audit.** Check DNS/cache/dial/redirect/proxy/pooling tenant/origin/trust scope, IPv4/IPv6 peer rebinding, TLS identity and no silent downgrade; cancellation and failure cannot bypass destination policy.
- [ ] **P10-05 — Native and process security audit.** Review extension/PTY C code, descriptor ownership, input validation, memory/integer safety, exec helper trust/permissions, process groups, signal delivery, cleanup and privileges; test invalid/unsupported configurations and failures.
- [ ] **P10-06 — Cancellation and cleanup fault injection.** Exercise abort/timeout/close/retirement failure, callback reentrancy, stale timer, restart, cancellation across stream, task, pool, resolver and process owners. Verify actual resource cleanup or retained bounded reservation.
- [ ] **P10-07 — Concurrency, fairness and boundedness.** Run concurrent adversarial/slow-peer cases for quotas, queue growth, memory, descriptors, streams, native jobs, terminal processes and scheduler starvation; confirm admission failure rather than unbounded workload.
- [ ] **P10-08 — Persistent host and supervisor isolation.** Verify request/tenant state reset, worker recycle, graceful/abrupt death, shutdown deadlines, readiness, faults and unrelated worker isolation; no new hosted ownership assumptions.
- [ ] **P10-09 — Diagnostics and quality analysis.** Audit bounded/redacted logs, optional metrics and tracing, no credentials/secret payloads, no high-cardinality unbounded labels. Run PHPForge QA, PHPStan/Psalm/taint, CodeQL (where configured), dependency/security scans and resolve findings at root.
- [ ] **P10-10 — Security and reliability gate.** Require green required analysis, tests and fault suites, risk/limitations register, no unresolved release-blocking security/stability defects or unreviewed suppressions. Sensitive findings use private reporting rather than public exploit details.

### P11 — Protocol, platform and integration certification

Depends on applicable capability implementation; targeted testing occurs within each preceding task; this is the full representative cross-product.

- [ ] **P11-01 — Define supported capability matrix.** List PHP >=8.4 on actual supported versions (including 8.5 and 8.6 when available/qualified), Linux NTS native extension, optional ext-event/openssl/sockets/zlib, prefork/portable, FPM, FrankenPHP, RoadRunner, Swoole/OpenSwoole. Include absence/unsupported cases; do not imply universal platform support.
- [ ] **P11-02 — Independent HTTP/1.1 and HTTP/2 peers.** Certify request/response framing, TLS/ALPN, streaming, gzip, trailers, redirects, pools, concurrent uploads/downloads and flow control against independent implementations, not Runwire self-tests alone.
- [ ] **P11-03 — Independent WebSocket and RFC 8441 peers.** Certify ws/wss, compression negotiation/decline, fragmentation, close, H2 multiplex and outbound if approved/shipped; verify unsupported paths and non-negotiated peers.
- [ ] **P11-04 — Real platform integration.** Run native extension build/use, inherited TCP/Unix/UDP validation and PTY external peer, real Swoole/OpenSwoole resolver, missing capability tests and portable runtime fixtures.
- [ ] **P11-05 — Real hosted runtime integration.** Certify actual FPM, FrankenPHP, RoadRunner, Swoole/OpenSwoole behavior where supported, streaming fidelity and cancellation within host authority; document any unimplementable feature.
- [ ] **P11-06 — Consumer compatibility and migration fixtures.** Exercise representative downstream integrations (including Runwire consumers in the Infocyph stack) with pinned fixtures and approved API migration; read-only external consumers unless separately authorized. Test installation with unchanged Composer dependencies.
- [ ] **P11-07 — Public API and config delta certification.** Produce complete 4.2-to-5.x API manifest/diff including constructors/properties/enums, config defaults, behavior/error and supported platform changes; reject unlisted breaking changes. Verify old/new examples and migration tests.
- [ ] **P11-08 — Interoperability gate.** Record exact candidate SHA, tool/peer versions, test results, matrix support and known limitations. Reject unsupported claims or unresolved release-blocking failures; require real peer/platform evidence for promoted capabilities.

### P12 — Comparative performance and release resource qualification

Depends on P02–P11. Use opt-in GitHub Actions for final workload matrix; earlier targeted benchmarks are required when changing hot paths.

- [ ] **P12-01 — Refresh A/A calibration.** Run pinned 4.2 versus itself using matched runner, PHP, extensions, OPcache, workers, warmup/cold and concurrency; verify result correctness and variance, freeze per-lane thresholds; do not interpret noise as gain.
- [ ] **P12-02 — HTTP matched A/B.** Run identical validated H1/H2 plaintext/TLS, minimal/large/streaming, mixed read/write and upload/download workload on 4.2 vs candidate with same feature policy; report successful RPM and resource/tail metrics.
- [ ] **P12-03 — New default/opt-in impact A/B.** Compare candidate raw/uncompressed/basic versus equivalent 4.2 mode separately from qualified enabled and mixed feature workloads; don't compare unequal coding or protocol semantics as speedup.
- [ ] **P12-04 — WebSocket and H2 mixed traffic A/B.** Measure H1 and H2 WebSocket where common, negotiated compression on/off, concurrent HTTP/WS, high fan-out, slow consumer and churn; report messages/sec, correct bytes/sec and HTTP RPM as appropriate.
- [ ] **P12-05 — DNS/pool/network A/B.** Measure DNS cache/miss/native/portable paths, connections, TLS handshakes, pool hits, overlap and saturation; separately report different backend/feature prerequisites and useful throughput.
- [ ] **P12-06 — Process, executor, socket and terminal A/B.** Measure startup, supervision, task fan-out, async I/O, process/PTY lifecycle, socket adoption and worker churn where equivalent; compare successful operations/sec, cleanup latency and resource ceilings.
- [ ] **P12-07 — Soak and scaling qualification.** Run sustained multi-concurrency curves plus >=30-minute representative persistent-worker/mixed soak; report queues, descriptor/process counts, memory slopes, errors, timeout/latency and recovery after slow peers. Reject progressive degradation.
- [ ] **P12-08 — Package/startup and OPcache A/B.** Measure production footprint, class loading, cold startup/warm repeated calls, worker capacity and OPcache; justify size/resource increases under measurable useful capability or throughput benefit.
- [ ] **P12-09 — Acceptance and regression triage.** Evaluate frozen budgets per workload; default <=2% median sustained RPM regression for stable critical equivalent lanes unless measured variance/approved exception justifies otherwise. Rerun inconclusive lanes; root-cause fix material regressions and repeat affected suites.
- [ ] **P12-10 — Performance promotion gate.** Publish reproducible raw artifacts, summary tables, successful throughput gains/losses, tails, CPU/memory/queue/FD metrics, runner/settings, A/A variance and limits. No fastest claim or release promotion without comparative evidence.

### P13 — Migration, documentation and release readiness

Depends on all implementation/qualification phases. Final certification follows plan cleanup on the exact prospective release SHA.

- [ ] **P13-01 — Finalize API and migration documentation.** Produce `docs/upgrade-5.0.rst` (or repository-consistent equivalent), exact API/config/default old-to-new mapping, replacement snippets, platform prerequisites, security/operational consequences and opt-out behavior. Announce incompatible changes before release.
- [ ] **P13-02 — Sync entire public documentation.** Update README, features, architecture, protocols, outbound/inbound/transport, process supervision, runtime/host support, configuration reference, security, troubleshooting, performance and roadmap including supported/unsupported boundaries, verified examples and version references.
- [ ] **P13-03 — Consumer-facing roadmap disposition.** For each seven item, publish actual implemented/promotion state, opt-in/default policy, real prerequisites and unsupported limitations; do not promise deferred capability. Retain separate 4.x compatible maintenance policy and honest future roadmap.
- [ ] **P13-04 — Finalize release metadata and package integrity.** Verify Composer requirements unchanged (unless separately authorized), packaging includes required native/runtime assets, excludes development material per project policy, documentation links and install metadata; no HTTP/3/QUIC/WebTransport restoration.
- [ ] **P13-05 — Resolve all outstanding PR and CI findings.** Review latest exact-head GitHub Actions, PR review discussions, source audit, CodeQL and quality/security results; fix root causes and resolve verified review threads. Keep PR draft and no auto-merge.
- [ ] **P13-06 — Audit scope and completion evidence.** Reconcile every task, engineering ruling, baseline/acceptance result, limitation and approved incompatibility against final code. No unchecked tasks or unsupported claims; blockers require explicit scope decision and requalification.
- [ ] **P13-07 — Prepare release notes and rollback guidance.** Document actual changes and qualified performance comparisons with limitations; migration/rollback to published 4.2 or suitable 4.x, explicit capability opts, and compatibility impact. The actual major-version decision follows verified incompatible changes.
- [ ] **P13-08 — Archive tracker and remove development-only files.** After all implementation tasks and candidate qualification, preserve completed tracker/decision/qualification links in PR and durable release evidence. Remove temporary `docs/plans/`/`qa/plans/` files and one-off workflows (existing certification rejects them). Do not delete public roadmap or durable fixtures.
- [ ] **P13-09 — Final exact-release-head certification (PR evidence after plan removal).** Run full required QA/analysis plus final pinned A/A–A/B, soak, reference/native/host and package/docs certification on the cleanup commit. Verify no skipped mandatory job, stale SHA, incomplete artifact or unapproved regression; record results in PR. Any subsequent change invalidates affected evidence and requires re-run.
- [ ] **P13-10 — Maintainer release decision (PR evidence).** Declare release-ready only when exact-head gates pass, scope decisions approved, docs/migration complete, reviews resolved and no blocking defect. Mark PR ready only on maintainer authorization; no automatic merge/tag/publish. Release owner decides version, merges and publishes.

## Decision and limitation register (initial, open)

| ID | Decision requiring evidence before adoption | Owning phase |
| --- | --- | --- |
| D01 | Primary streaming type/API, callback convenience, public replacement/removal list and ownership. | P01/P02 |
| D02 | HTTP compression eligibility, raw representations, which directions may be automatic; safe default/opt-out. | P03 |
| D03 | WebSocket negotiated message policy, no-context-takeover, per-message compression eligibility. | P04 |
| D04 | Inbound H2 default eligibility; outbound RFC 8441 feasibility, capabilities/fallback and support boundary. | P05 |
| D05 | Native DNS preferred host and worker fallback; preserved admission under noninterruptible native work. | P06 |
| D06 | Explicit service-manager adoption/manifest, unsupported inherited TLS and portable listener fallback. | P07 |
| D07 | Explicit native PTY selection, trusted helper path/capability and process retirement guarantees. | P08 |
| D08 | Approved API/default delta, actual major-version compatibility impact, benchmark budgets and release qualifications. | P00/P01/P11/P12/P13 |

State for each: proposed → approved/implemented → verified (or blocked/approved scope disposition). Proposed choices are not proof of implementation or permission to weaken safeguards. Additional concrete decisions may be added as evidence emerges; never convert an unresolved decision into a shipped-feature claim. All decisions affecting public defaults need explicit maintainer approval before final promotion.

## Task evidence and blockers

Initial evidence: published tag/main alignment, roadmap and engineering-principles source, repository tree and relevant docs/workflows inspected during planning. No implementation or CI claim yet. At execution, append compact entries or link an existing audit artifact/PR record using the task evidence format above. Capture exact failed checks and root-cause remediation, not a list of repeated attempted commits. Sensitive security evidence belongs in appropriate private reporting channels, with only sanitized status in this public tracker.

| Task | Status | Decision and affected boundary | Rules and required evidence | Hosted run and tested SHA | Remaining evidence |
| --- | --- | --- | --- | --- | --- |
| P00-01 | Verified (identity scope) | [Frozen identity](../../qa/release-baseline/runwire-4.2.json) records the published annotated tag object, peeled commit, full tree, Composer blob and property-inclusive API fingerprint. [Source Audit](../../.github/workflows/source-audit.yml) rejects moved tags, mismatched baseline trees or candidate checkouts, and manifest drift. | EXEC-01/02/03, CORE-01, FLOW-01/02, COMPAT-02, CONFIG-01, OPS-08. Scope is CI-only. Preserve dependency/API contracts and the existing audit checks. Require the identity and API artifacts from the candidate SHA. | [Published Source Audit](https://github.com/infocyph/Runwire/actions/runs/50218935602), `6c010c70601d0c9294f832cbee5905f19a393eea`, supplied the 474-declaration manifest. The identity check passed in [Source Audit](https://github.com/infocyph/Runwire/actions/runs/50442214357) at `cf46d7d313c3eee5f74b0fe6620cbdfff8b437a2`. Local `composer ic:ci` passed through the installed pre-commit hook with ext-event and loopback enabled. | P00-04 owns the declaration/dependency comparison against 4.2. P00-06 owns calibration and qualification comparators. |
| P00-02 | Implemented, hosted verification pending | [4.2 capability inventory](runwire-5.0-baseline-inventory.md) traces the seven capabilities to their public APIs, backend owners, configuration, known gaps, tests and docs. | EXEC-01/02/03, CORE-01, COMPAT-01/02, REQUEST-01, SEC-01, DATA-03, OPS-08. Source-backed inventory only. Preserve all current selection, ownership and security rules and require release evidence before promotion. | [Published Source Audit](https://github.com/infocyph/Runwire/actions/runs/50218935602), `6c010c70601d0c9294f832cbee5905f19a393eea`, anchors the reviewed 4.2 source. Exact inventory commit checks pending. | P01–P08 own design decisions and behavioral verification. |
| P00-03 | Implemented, hosted verification pending | [Runtime inventory](runwire-5.0-runtime-inventory.md) records execution owners, exact production and archive footprint, dependency boundaries and OPcache usage. | EXEC-01/02/03, CORE-02, CONFIG-01/02, MEM-01, OBS-01, OPS-08/10. Measure source, archived payload and loaded scripts independently. Keep installed dependency and platform observations tied to their measured configuration. | [Exact 4.2 package](https://github.com/infocyph/Runwire/actions/runs/50218935567) at `6c010c70601d0c9294f832cbee5905f19a393eea`. [Hosted OPcache measurement](https://github.com/infocyph/Runwire/actions/runs/50218034755/artifacts/17193751672) at `887e5a671308513298610ae98a37f865627677a7`, with identical measured source blobs and Composer configuration. | Structural evidence only. P00-07 owns 4.2 A/A; scope and throughput qualification remain separate. |
| P00-04 | Implemented, hosted verification pending | [Source Audit](../../.github/workflows/source-audit.yml) compares the live 4.2 manifest and dependency requirements, retains the historical 3.1 migration against the published tree, and emits unexpected, missing and duplicate approvals. The [reviewed delta ledger](../../qa/release-baseline/runwire-5-api-deltas.json) starts empty. Each future entry must match the complete reported `delta` and provide an `approval` and `migration` reference. | EXEC-01/02/03, FLOW-01/02, COMPAT-02, CONFIG-02, OPS-08. Preserve complete public-property inventories and interface and enum additive-risk checks. Compare the declaration object including before/after values. | [Published 4.2 Source Audit](https://github.com/infocyph/Runwire/actions/runs/50218935602) preserves the prior comparison. The local gate matched the published 4.2 manifest and covered ten cases including missing, unexpected, duplicate and mismatched approvals. | Run the exact batch revision through Source Audit after push. D08 remains open. |
| P00-05 | Implemented, hosted verification pending | The PHPForge reusable workflow checks out its caller event ref. [Security & Standards](../../.github/workflows/security-standards.yml) therefore uses the feature-branch push for same-repository 5.0 QA and suppresses the duplicate PR job. Ordinary and fork PRs retain merge-result QA. Package, docs and native jobs now check out the explicit PR head. | EXEC-01/02/03, FLOW-01/02, OPS-08/11. Keep all ordinary lanes, `ubuntu-latest` on Linux, cancellation groups, real Windows/macOS process fixtures, tagged release conditions and expensive-work gates. Inspect all 14 workflow declarations and confirm actual event and checkout SHAs after publishing the batch. | Local YAML inspection covered runner, trigger, concurrency and checkout settings. Exact feature-branch and PR checks pending. | Verify the single PHPForge execution on the pushed head and the associated PR jobs. |

P00 baseline QA issue. The [PHP 8.4 prefer-lowest job](https://github.com/infocyph/Runwire/actions/runs/50442214831/job/155641092002) failed on `cf46d7d313c3eee5f74b0fe6620cbdfff8b437a2` when `SupervisorLiveAutoscaleTest` did not observe scale-in to one worker. The identity commit changed neither the test nor its runtime sources. A failed-job rerun was requested at the same SHA. The P00 gate requires diagnosis and a passing hosted batch.

## Release definition of done

- All seven roadmap capabilities have complete implemented and qualified paths or an explicit, reviewed and documented non-shipping disposition grounded in independent evidence. No unapproved missing functionality or silent change of defaults.
- Complete all release-blocking tasks, approved decisions and exact-head verification. No material regression, open blocking review/security finding, stale/unknown check, undisclosed unsupported path, unbounded resources or unreviewed bypass.
- Freeze comparator and candidate, publish reproducible exact-head qualification artifacts, release notes, migration, examples and support matrix. Archive tracker and remove temporary development artifacts before final certification.
- The maintainer alone decides whether 5.0 is appropriate and authorizes merge/release. Keep `main` untouched by this branch; no auto-merge or publication.

