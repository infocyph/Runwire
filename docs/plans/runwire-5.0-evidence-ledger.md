# Runwire 5.0 contract and evidence ledger

Use the [roadmap tracker](runwire-5.0-roadmap.md) for task status, approval references and exact-head GitHub Actions evidence. The [4.2 capability inventory](runwire-5.0-baseline-inventory.md) and [runtime inventory](runwire-5.0-runtime-inventory.md) establish the existing API, package and runtime scope. The local P00–P04 batch may proceed with hosted evaluation pending. Published compatibility, security and performance claims require the corresponding evidence below.

## Rules by boundary

| Boundary and owning tasks | Applicable rules and ruling | Required evidence |
| --- | --- | --- |
| Every change and its workflow (all phases, P00-04–09) | EXEC-01/02/03, CORE-01/02, FLOW-01/02/09/12. Review real callers, preserve unmodified behavior, report discrepancies under the owning task and keep detectors active. | Scoped diff, affected tests, local PHPForge result and reproducible hosted revision. If a gate fails, retain its diagnostics and verify any correction on the revision that contains it. |
| Compatibility, capability and dependency selection (P01-01–03/06/08, P06–P08, P13) | COMPAT-01–05, TYPE-01/02, STRUCT-01–17, CONFIG-01–06, OPS-01/08–11. Keep existing types, named arguments, package floor and resource ownership. Select capabilities within the validated owner’s lifetime. | 4.2 declaration diff, full approved delta and migration references where required, PHP matrix with optional capability present and absent, archive/consumer results and startup evidence. |
| HTTP streams, pool and response lifecycle (P01-04/05/07, P02, P05) | REQUEST-01/03–05, MEM-01–09, DATA-03/05–07, OPS-02/05/06. Bound buffering and work per turn. Keep credit and finalization with their existing stream or connection owner. | H1/H2 framing, semantic and peer tests, starvation/drain/cancellation and pool settlement, host response limitations, topology-specific resource high water and repeated teardown. |
| Codec policy and protocol selection (P03–P05, P10-02–05) | SEC-01–10 where material to the boundary, TYPE-01, REQUEST-03–05, MEM-01/07/09, DATA-03/05. Keep secret-bearing content out of automatic compression. Preserve validated negotiation, byte and time ceilings, and framing or metadata after transformations. | Positive interop on the approved profile, identity/raw and no-extension lanes, malformed and unsupported peer metadata, size/expansion limits, codec release and cancellation. Use relevant standard algorithms and preserve established security boundaries. |
| DNS, TLS, descriptor and process authority (P05–P08, P10-04–08) | SEC-01–03, DATA-03/04, CONFIG-02/05, OPS-01–06. Maintain outbound policy, explicit adoption and launch authority. Host cancellation must retain responsibility for work that has yet to retire. | Native and portable paths, unsupported capability and explicit requirement checks, address and TLS denial, real descriptor transfer, process wait and retirement, lease reuse and host isolation. |
| Throughput, diagnostics and release operations (P09–P13) | PERF-01–07, MEM-01–09, OBS-01–04, CONFIG-01/06, OPS-07–12. Measure validated throughput and resource safety on reusable versioned artifacts with disabled telemetry as the default workload. | Matched 4.2 A/A then A/B, exact SHA, workload-specific limits, tail latency, errors, memory slope, descriptors, workers, loaded script footprint and consumer smoke. |

Security and cryptography rules apply when a task touches the corresponding trust or protocol boundary. Requirements for persistence, credential handling and background work apply only where the task changes the relevant ownership or configuration. Record any task-specific ruling in the roadmap when the source change is made.

## P10 candidate acceptance boundaries

| Boundary | Disposition and verification |
| --- | --- |
| Compression | HTTP content coding and compressed WebSocket sends require explicit eligibility. Keep secret-bearing representations ineligible. Decode gzip with bounded input, output and workspace controls and reject Brotli/Zstandard on decoded HTTP paths. The [independent HTTP coding](https://github.com/infocyph/Runwire/actions/runs/50598663495) and [WebSocket](https://github.com/infocyph/Runwire/actions/runs/50598663448) matrices cover negotiated and raw alternatives. |
| Dialing and transport | Keep validated destinations and TLS identity at the original authority. RFC 8441 is explicit and requires a verified h2 connection and the peer setting. Use the direct listener path after D06. The [H2 reference](https://github.com/infocyph/Runwire/actions/runs/50598663507) and [portable runtimes](https://github.com/infocyph/Runwire/actions/runs/50598663514) cover independent peers and listener ownership. |
| Host cancellation and processes | Native coroutine DNS may continue after logical cancellation. It keeps its bounded admission until retirement; bounded worker DNS is selectable at setup. Host adapters keep the host's worker and event-loop ownership. Dedicated PTY operations were removed under D07. The [Swoole family](https://github.com/infocyph/Runwire/actions/runs/50598663600), [real hosts](https://github.com/infocyph/Runwire/actions/runs/50598663570) and [process faults](https://github.com/infocyph/Runwire/actions/runs/50598663478) cover these boundaries. |
| Analysis and review | [PHPForge QA and analysis](https://github.com/infocyph/Runwire/actions/runs/50598659172) and [source audit](https://github.com/infocyph/Runwire/actions/runs/50598663498) passed at `16d0d4a4d0b696da5e33356c4efd2f40c94fbed3`. Per-file sanitizer evidence and skip exceptions retain the reviewed Composer policy. All four review threads were resolved. The final-release gate repeats required QA after cleanup. |

## P00 calibration and comparison budgets

Use the published 4.2 SHA and the batch’s exact tooling SHA. The first hosted A/A runs after the P00–P04 push. Existing gates remain in force during calibration and later comparisons. Additional workload-specific latency, CPU and peak-memory ceilings must be frozen from representative baseline data before their A/B runs.

| Lane | Method and boundary |
| --- | --- |
| Matched sustained H1 | Five alternating pairs, concurrency 16, 30-second warm-up per trial and 180 measured seconds per trial. Both servers use the same pinned physical core and the load generator uses a different physical core. Require all responses correct and zero errors/timeouts. Both directions of A/A must pass with CV below 2.5% and throughput within the 2% gate. In A/B tolerate at most a 2% loss of median validated throughput. Fail if p95 or p99 increases by more than both 15% and 0.5 ms, or if peak RSS exceeds baseline RSS × 1.10 + 4 MiB. |
| 30-minute native H1 soak | Keep the existing [soak assertions](../../benchmarks/soak_resource_profile.php) for valid sample coverage, late-window memory, descriptor medians and process count. A correct stream must retain stable queues, retire sockets and leave no worker capacity stranded. Report the measured resource slope with the raw samples. |
| H2 mixed or slow-stream comparison | Compare matched stream, connection and worker counts and the same payloads. Use the 2% gate for the equivalent critical throughput lane. Preserve per-stream, connection and worker byte ceilings, correct credit retirement, zero validation errors and no growth under stalled readers. Observe sibling latency as a separate result. |
| Optional HTTP and WebSocket codec comparison | Compare feature-disabled and previously supported explicit codec paths to equivalent 4.2 traffic. Benchmark newly added policy paths by measurement of correct operations, bytes, CPU, p95/p99, queued bytes and retirement under slow peers. A workload without equivalent 4.2 semantics gets a characterization baseline. Wire/decoded byte ceilings, per-turn work and native-context capacity stay enforced in all lanes. |

## Peer and platform evidence

The independent WebSocket fixture exercises the eligible message API over ws and wss. The TLS H2 reference also verifies compressed echo on a separate tunnel while retaining plain, pressured and denied streams. The pinned peers passed locally. The hosted PHP matrix and matched codec workload comparisons remain pending.

| Capability | Baseline path and independent gate | Promotion evidence still required |
| --- | --- | --- |
| HTTP streaming | Native Select and ext-event [Portable Native](../../.github/workflows/portable-native.yml), H1 framing fixture under [tests/interop](../../tests/interop), independent HTTP/2 [hyper-h2](../../.github/workflows/http2-independent-reference.yml) on 8.4/8.5/8.6. [Hosted adapters](../../.github/workflows/real-host-acceptance.yml) exercise FastCGI, FrankenPHP and RoadRunner. [Swoole-family](../../.github/workflows/swoole-coroutine.yml) qualifies live reactor paths. | Compare buffered and incremental ingress, push and pull, paired flow-control isolation, early response and peer disconnect. Report the host-specific buffering and cooperative cancellation limit separately. |
| HTTP content coding | Native H1/H2 framing and codec settlement in [HttpClientCompressionTest](../../tests/HttpClientCompressionTest.php). Existing body framing peers remain independent on either protocol. | The independent h11/hyper-h2 fixture checks gzip, and [HTTP Content Coding Reference](../../.github/workflows/http-content-coding-reference.yml) checks the separate PHP Brotli and Zstandard encoders with independent Python representations. Exact hosted extension coverage and local fallback passed. Sustained comparisons and resource promotion remain open. |
| WebSocket deflate and H2 extended CONNECT | Independent [Python ws/wss](../../.github/workflows/websocket-independent-reference.yml) and [H2 peers](../../.github/workflows/http2-independent-reference.yml), including the [RFC 8441 fixture](../../qa/reference/websocket_h2_reference.py) for server-side interop. | Validate uncompressed, opted-in, mixed-message, fragmentation, context limits, sibling H2 isolation and negotiated transport behavior. The exact WebSocket workflow exercises independent inbound and outbound RFC 8441. |
| Native DNS | [Swoole/OpenSwoole coroutine jobs](../../.github/workflows/swoole-coroutine.yml) and portable worker-based tests in PHPForge QA. | Native supported PHP builds and backend names, refusal or noninterruptible cancellation, bounded admission, worker fallback, finite timeout and peer-policy parity. |
| Terminal I/O | [Portable native matrix](../../.github/workflows/portable-native.yml) and [process platform correctness](../../.github/workflows/process-platform.yml). | Test real inherited CLI descriptors, ordinary pipe and null I/O, platform-specific cancellation and retirement. Historical [dedicated PTY evidence](https://github.com/infocyph/Runwire/actions/runs/50572976457) predates the D07 removal. |

## Compatibility decisions

The roadmap’s D01–D08 entries own public API and default choices. The [reviewed API delta ledger](../../qa/release-baseline/runwire-5-api-deltas.json) lists each approved declaration change only after the maintainer approves it. Matching an API delta does not qualify a behavior change. For each proposed default change, record the previous behavior, replacement, platform scope, opt-out, risks and rollback before approval. The initial local batch retains 4.2 defaults and gates new behavior through explicit policies.

## Open qualification gates

The [master tracker](runwire-5.0-roadmap.md#master-tracker) counts implementation and verification by task. D06 and D07 close the inherited socket activation and bundled PTY scopes. Their 16 original tasks are retained as approved removals for traceability.

The PHP-only candidate at `5792e13022dfb94473f61d696f24f0040b42318a` passed [PHPForge](https://github.com/infocyph/Runwire/actions/runs/50628608365), [source audit](https://github.com/infocyph/Runwire/actions/runs/50628614589), [package acceptance](https://github.com/infocyph/Runwire/actions/runs/50628614562), and the [strict docs check](https://github.com/infocyph/Runwire/actions/runs/50628614486). The table records release qualification separately.

## Candidate acceptance

The [candidate performance run](https://github.com/infocyph/Runwire/actions/runs/50628636570) used published 4.2 at `6c010c70601d0c9294f832cbee5905f19a393eea` and the candidate at `5792e13022dfb94473f61d696f24f0040b42318a`. All three same-version controls and candidate comparisons passed within their matched runners. Each phase used five alternating paired samples, 30 seconds of warmup and 180 seconds of measurement per trial. The artifacts preserve the observed PHP environment, affinity, peers, individual samples and budget decisions.

| Fixed workload | 4.2 median validated operations/s | 5.0 candidate median | Change | p99, 4.2 to candidate | Peak summed RSS, 4.2 to candidate | Evidence |
| --- | ---: | ---: | ---: | --- | --- | --- |
| Plaintext H1 | 8,952.487 | 8,997.181 | +0.499% | 3.20 to 3.16 ms | 136.36 to 135.96 MB | [Raw H1 artifact](https://github.com/infocyph/Runwire/actions/runs/50628636570/artifacts/17369398712) |
| TLS H2 | 7,978.543 | 7,977.680 | −0.011% | 7.93 to 7.94 ms | 122.49 to 122.27 MB | [Raw H2 artifact](https://github.com/infocyph/Runwire/actions/runs/50628636570/artifacts/17370276595) |
| Plain WebSocket | 47,945.127 | 47,774.960 | −0.355% | 0.291 to 0.295 ms | 110.67 to 111.22 MB | [Raw WebSocket artifact](https://github.com/infocyph/Runwire/actions/runs/50628636570/artifacts/17369538429) |

The A/B throughput CVs stayed below 0.91%. The measured H2 client used 46.92% to 49.06% of its assigned CPU. H2 held one TLS connection with eight streams and validated every 768-byte response. The paired budgets and the original failed H1 observation remain in the record. Independent repeat H1 results passed with the same implementation and the same budgets. Unpaced optional codec and DNS rates remain workload diagnostics.

The [fixed H1 soak](https://github.com/infocyph/Runwire/actions/runs/50628636570/artifacts/17367979188) validated 51,401,748 responses over 1,800.002 seconds with p99 2.01 ms and no validation failures or errors. The [mixed worker soak](https://github.com/infocyph/Runwire/actions/runs/50628636570/artifacts/17367469585) validated 2,105,565 responses and 191,415 deliberate H2 stream cancellations over 1,800.066 seconds. Three persistent workers completed the full concurrency curve and recovered without pending restarts. Both soak resource gates passed.

## Final release closeout

| Tasks | Current evidence | Requirement to close |
| --- | --- | --- |
| P13-08, P13-09 | The [release workflow](../../.github/workflows/release-certification.yml) requires tracker cleanup for final certification and runs an immutable pinned SHA. | Preserve the approved decisions, open/closed evidence and migration links before removing the temporary plan. After qualification and cleanup, run the mandatory exact-head matrix. |
| P13-10 | [PR #27](https://github.com/infocyph/Runwire/pull/27) remains a draft. | The release owner decides readiness, version, merge, tag and publication after the final evidence passes. |
