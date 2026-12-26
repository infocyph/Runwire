Observability, diagnostics and incident triage
==============================================

Observable signals are part of correctness
------------------------------------------

A service with a listening port can still be failing: requests may
timeout, the event loop may starve, accepted H2 streams may be reset,
or child workers may restart endlessly. Measure successful response
completion and the owner lifecycle, not only the number of sockets
created.

Use structured logs, versioned metrics and reproducible source
evidence, with secrets redacted. A human-readable status line is not
a replacement for an event, timestamp and error category.

Metrics taxonomy
----------------

.. list-table:: Minimum operational metric contract
   :header-rows: 1
   :widths: 29 35 36

   * - Signal
     - What to capture
     - Why it matters
   * - Throughput
     - Successful RPS and attempted/admitted/completed counts
     - Detect silent loss or retries hiding errors
   * - Latency
     - p50/p95/p99 request latency and reactor callback delay
     - Distinguish slow downstream from busy loop
   * - Connections
     - Active sockets, pending dials, leased/idle pools
     - Catch capacity and reuse leaks
   * - Protocol
     - H1 framing failures and H2 stream resets/GOAWAY
     - Isolate protocol-specific regression
   * - Workers
     - Desired/current count, generation, restarts, readiness, pending stops
     - Detect failed autoscale or reload
   * - Memory and OS
     - Per-worker/parent RSS, open FD, CPU user/system, process count
     - Detect resource growth
   * - Executor
     - Process count, queued and active jobs, errors, cancellations
     - Find off-loop file/DNS bottlenecks
   * - Security
     - TLS peer verification, auth rejection and policy violations
     - Distinguish attack from dependency outages

Counters must have stable semantics across PHP versions and the host
driver. An accepted request means the protocol handler has reached
admission; a connection attempt is earlier in the lifecycle.
Never convert a failed request into an apparent successful RPS by
counting submission rather than completion.

Diagnostics surfaces
--------------------

The source provides `LoopDiagnosticsSnapshot`,
`CoroutineDiagnosticsSnapshot`, `RuntimeMetricsSnapshot`,
`SupervisorStatus` and worker lifecycle events. Their precise
fields are defined by their PHP declarations; do not assume every
metric exists on every driver or that host-owned
runtimes expose native worker PID details.

The native supervisor's `status()` and `onEvent()` can be used by
an operational control plane. Emit enough identity to correlate
worker group, PID, slot and generation, but avoid unbounded
high-cardinality labels such as arbitrary user IDs or full URLs.

See :doc:`monitoring` for the installed status command, exit codes and
structured supervisor lifecycle logging.

Event-loop latency versus response latency
------------------------------------------

Event-loop timer delay measures scheduling contention. HTTP response
latency includes DNS/dial/TLS, queue wait, application processing,
socket backpressure, peer read rate and connection closure.
An excellent loop p99 does not prove users experienced low p99.

For example, a native 120-second harness recorded low loop jitter
and successful HTTP local-client p99 separately. Those measurements
are staging diagnostics, not general production performance promises.

Optional instrumentation cost
-----------------------------

Disabled H1/H2 pool instrumentation does not allocate a wait collector,
read an additional timing clock, or mutate instrumentation counters.
H1 allocates its optional collector on first enabled admission; the
manager disables unused metrics before that point. Trace scopes allocate
Fiber storage only for an actual Fiber context, and an empty scope returns
the original callable closure. The optional latency and on-demand pressure
views likewise do not allocate samples or perform additional clock reads
when unused. Mandatory protocol, ownership, lifecycle and resource counters
remain active; they are not debug instrumentation and must not be removed.
Matched disabled-overhead measurements are a separate release gate.

Optional duration distributions
-------------------------------

Call ``RuntimeMetrics::enableLatencyDistributions()`` before serving traffic
and sample ``latencyDistributions()`` on demand. Disabled collectors return
null and allocate no histogram. Four fixed series distinguish HTTP/1.1 and
HTTP/2 request completions and recorded connection closes. Samples include
failed and cancelled completions. A nonpositive connection duration is
unavailable under the existing close-counter contract and is not sampled;
no extra clock reads, request identifiers
or raw URLs are retained. The 16 ascending inclusive nanosecond bounds span
100 microseconds to 60 seconds; the seventeenth bucket records longer samples.
Counts are noncumulative; sum and counters saturate at the integer ceiling.
Estimate percentile upper bounds by accumulating the buckets, not by claiming
exact percentiles. The overflow bucket has no finite upper bound.
A snapshot is a worker-local value copy; enabling twice does not reset it.
Aggregate network and loop high-water observations cannot reconstruct event
samples and are not added to these distributions. The existing versioned
worker IPC snapshot is unchanged; hosts may explicitly export the optional
worker-local histogram through their own metrics collector. This is not
end-to-end outbound latency or a supervisor-wide histogram.

Native HTTP backpressure
------------------------

Read ``RuntimeMetrics::httpBackpressure()`` on demand within an attached
native HTTP worker. The result contains fixed ``http1`` and ``http2``
groups, counting live HTTP connections, unread request body bytes and
pressured request bodies, transport read/write queued bytes, and
transport read/write pressure. HTTP/2 also reports queued response
stream bytes, pressured response streams, streams with pending DATA
blocked by the connection or stream send window, and encoded protocol
wire bytes not yet accepted by the socket queue. These are live gauges,
not cumulative events, and do not count the same queued bytes in both
protocol and transport queues. HTTP/1.1 does not expose HTTP/2-only fields.
A connection upgraded to WebSocket is no longer an HTTP pressure owner.

The view reads the existing bounded connection and stream inventories
only when called. No per-request allocation, extra clock, polling timer,
or automatic export is added. A native worker with no active HTTP
connections returns zero gauges; an unattached or host-owned runtime
returns null. The versioned supervisor IPC snapshot is unchanged:
collect this view explicitly within the native HTTP worker, not as a
supervisor-wide, host-native, outbound, or kernel buffer measurement.

Outbound pool accounting
------------------------

H1 ``BoundedConnectionPool::metrics()`` (enabled by the H1 session)
counts leases, fresh dial permits, and healthy idle reuse. H2
``PooledHttp2Session::metrics()`` is opt-in through ``enableMetrics``;
counts physical dial reservations, first admitted stream per connection,
subsequent admitted streams, queue rejections and waiter overflow. H2
reuse means another stream on an established connection, not necessarily
an idle socket. Both report the count, sum and maximum of monotonic queue
wait durations on grant or rejection, including cancellation. Immediate H1
lease grants and overflow before queue admission are not wait samples.
No tenant, URI or credential labels are exported. Disabled timing does
not read a separate clock or allocate a timing collector. Queue counts
and lifetime samples describe admission, not successful HTTP responses.

OpenTelemetry semantic mapping
------------------------------

``RuntimeTelemetryView::scalars()`` and ``histograms()`` are on-demand
external-producer views, not an OTLP exporter or an SDK. They use seconds
for durations, ``By`` for byte measures, explicit counter/gauge kinds and
fixed ``network.protocol.version`` attributes for worker-local histograms.
The OpenTelemetry HTTP conventions require attributes this aggregate does
not retain (including method and conditional error classification), so
names remain in the ``runwire.*`` namespace rather than impersonating
``http.server.request.duration``. Requests admitted are not successful
completions. Counts and histograms describe cumulative worker-local state;
never add cumulative observations repeatedly to a synchronous counter.
Histogram counts are noncumulative per bucket; the overflow bucket has
no explicit upper bound. Saturated series are omitted because a clamped
sum/count is not exact. Disabled collection returns null. An external
producer supplies resource identity, worker generation, temporality and
Unix-epoch observation timestamps; the runtime's monotonic timestamp is
not a Unix timestamp. No SDK, wire format or automatic export is added.
See https://opentelemetry.io/docs/specs/otel/metrics/data-model/ and
https://opentelemetry.io/docs/specs/semconv/http/http-metrics/.

Structured logging
------------------

Include timestamp, source revision, runtime driver, worker group,
generation, operation, request correlation and terminal reason.
For transport errors, include bounded protocol state and high-level
error code. Avoid logging raw Authorization, Cookie, Proxy-Authorization,
TLS private keys, client-cert contents and response bodies.

Do not print stack traces for every transient EAGAIN/EWOULDBLOCK from a
nonblocking accept poll; record expected retry conditions separately.
Do **not** globally suppress PHP warnings: unexpected failures should
remain visible and fail QA.

Fault taxonomy
--------------

.. list-table:: Diagnose by symptom
   :header-rows: 1
   :widths: 31 69

   * - Symptom
     - Check
   * - Reactor lag rises
     - Blocking callbacks, long task loops, GC pressure, synchronous DNS/file ops
   * - Pending dial count grows
     - Resolver worker pressure, unreachable IPs, incomplete cancellation
   * - TLS works on IP but not hostname
     - Original host/SNI/ALPN and trust root verification
   * - H2 sibling resets on stop
     - GOAWAY, accepted header state, drain timer and stream output credit
   * - Stable RPS but growing RSS
     - Unbounded body queues, idle pools, leaked request scopes
   * - Worker crash loop
     - Restart budget, exit code, callback exception and retained sockets
   * - Autoscale oscillates
     - Invalid telemetry, window length, min/max and cooldown configuration
   * - File jobs stall
     - Process spawn availability, queue length and worker lifetime
   * - cPanel/host fails to bind
     - Port permissions, process/extension restrictions and chosen driver

Triaging a failing request
--------------------------

1. Identify protocol, transport and host driver.
2. Find the request or stream admission event and terminal completion.
3. Identify the exact failure phase: DNS, connect, TLS, parser,
   application, writer, drain or forced termination.
4. Correlate the owning PID/generation and cancellation deadline.
5. Check metrics for queue growth or loop starvation.
6. Reproduce with one independent peer before introducing load.
7. Run targeted tests, then the full CI lane on the same source SHA.
8. Capture a sanitized evidence artifact and the rollback decision.

Incident probes and golden paths
--------------------------------

.. code-block:: console

   vendor/bin/pest tests/Http2ConnectionTest.php tests/DialerTest.php
   php tests/smoke/native_listener_fork_smoke.php
   php tests/smoke/native_autoscale_http_traffic.php

For independent H2 reference and matched retained workloads, prefer the
dedicated automated workflows. File a bug with minimal steps, actual
and expected wire behavior, PHP/runtime version, extension inventory
and exact source SHA. See :doc:`performance-qa-handbook-3.0` and
:doc:`production-operations-3.0`.


Explicit W3C trace context propagation
--------------------------------------

Runwire 4.0 provides an opt-in, dependency-free
`Tracing\\TraceContext` carrier that strictly validates version-00
`traceparent` and bounded `tracestate`, creates child span IDs and
injects or extracts sanitized HTTP headers. Bind the carrier to an
explicit `RequestContext`; completion clears the owned attributes.
Fiber/executor code must carry that request context explicitly.
No ambient global trace context, automatic distributed context forwarding
or OpenTelemetry SDK is claimed. An application may bridge the carrier to
an OpenTelemetry SDK on its own integration boundary.

Do not automatically reuse inbound trace headers across tenants. Parsing
rejects duplicate traceparent, all-zero identities and malformed or
oversized tracestate. The outbound `inject()` method replaces earlier
trace headers, retaining other headers. Validation is covered by
`tests/TraceContextTest.php`.


Scoped Fiber trace propagation
------------------------------

`Tracing\\TraceScope` adds explicit per-owner Fiber propagation without
process-wide static context. Use `run($trace, $callback)` for request-local
ownership and `wrap($callback)` before dispatching a task to another Fiber
or deferred callback. Restoration is guaranteed in `finally`, including
exceptions. A suspended Fiber retains its own context while the parent
continues independently; `WeakMap` does not retain completed Fibers.
Create separate scope objects after fork and for untrusted tenant boundaries.
This is not an automatic PHP executor IPC or SDK integration: pass validated
carrier headers or metadata explicitly at each process boundary.


Executor completion trace ownership
-----------------------------------

An opt-in `TraceScope` passed to the final `ProcessExecutor`
constructor argument captures the submitting request or Fiber's
trace context. Completion and cancellation callbacks execute under
that captured scope, even if another request has since submitted work
from a different trace. Each callback restores the prior scope in
`finally`. The executor's worker process still handles only the fixed
bounded DNS and filesystem operations; this callback propagation
does not automatically export trace metadata to an external worker
or telemetry SDK. It never makes unrelated tenant traces process-global.


Complete trace propagation and restoration walkthrough
------------------------------------------------------

**When:** correlate one inbound HTTP request with explicitly started
outbound calls and subprocess completions. Do not use a trace ID as a
security token. No global trace exporter is installed by Runwire.

.. code-block:: php

   <?php

   declare(strict_types=1);

   use Infocyph\Runwire\Http\Headers;
   use Infocyph\Runwire\Tracing\TraceContext;
   use Infocyph\Runwire\Tracing\TraceScope;

   $carrier = Headers::fromArray([
       'traceparent' => '00-' . str_repeat('1', 32)
           . '-' . str_repeat('2', 16) . '-01',
   ]);
   $incoming = TraceContext::fromHeaders($carrier);
   if ($incoming === null) {
       throw new RuntimeException('Validated trace is required');
   }

   $scope = new TraceScope();
   $scope->run($incoming, static function () use ($scope): void {
       $child = $scope->current()?->child();
       if ($child === null) {
           throw new LogicException('Scope not entered');
       }
       $outbound = $child->inject(new Headers());
       echo $outbound->first('traceparent'), PHP_EOL;
   });

   if ($scope->current() !== null) {
       throw new LogicException('Trace context leaked');
   }

Use ``TraceScope::wrap()`` to explicitly capture the current context
before scheduling a deferred callback or Fiber. An opt-in executor
constructed with ``traceScope: $scope`` restores the submission's
context for its result callback, including cancellation. Inside-worker
trace export and automatic cross-process propagation are **not**
included. Verify with ``tests/TraceContextTest.php``,
``tests/TraceScopeTest.php`` and
``tests/ProcessExecutorTraceScopeTest.php``.


Troubleshooting example: latency with apparently healthy workers
----------------------------------------------------------------

Suppose the server reports few errors but p99 rises during file
downloads. Do not increase the worker count first. Check four
separate measurements: HTTP completion p99, reactor timer delay,
``ProcessExecutor`` queued/active jobs and outbound buffered bytes.
If loop delay rises, inspect blocking callbacks; if only file queue
rises, measure worker throughput and admission. If only HTTP
completion p99 rises, inspect downstream drain pressure or TLS.

**What to record:** request completion count rather than attempts;
the exact worker generation, source SHA, operating-system descriptor
count, RSS and the first terminal failure. Run
``tests/AsyncFilesystemSocketFairnessTest.php`` to reproduce
file/network fairness independently of production credentials.
Observability is evidence for an operational decision, not a reason to
relax queue or body limits.

UDP pressure and loss
---------------------

The additive DatagramListener and DatagramClient diagnostics snapshots
separate accepted datagrams, application size/metadata rejections, full
receive batches and local send outcomes. A full batch signals work-budget
saturation, not proven packet loss. A successful send reports local socket
acceptance, not remote delivery. Portable PHP streams do not expose a
verified per-socket kernel drop count; kernelDroppedDatagrams is therefore
null, never an invented zero. Use protocol sequence numbers or qualified
external host telemetry for loss measurement.

Request failure classification
------------------------------

The first recorded request cancellation maps through one fixed error taxonomy
for direct metrics and the shared application lifecycle. A scope failure is a
handler exception; deadline expiry is distinct from a peer cancellation;
host cancellation and worker shutdown use the transport-error category.
Cancellation takes precedence over handler and reset failures for the single
request-failure count. Cleanup failures still mark the worker unhealthy and
retain their exception evidence, without counting the same request twice.

Bounded diagnostic exports
--------------------------

Both direct serialization and received metric snapshots project only the
fixed error/protocol enum keys. Unknown or negative counters cannot add
labels, and nonfinite worker durations become zero at export. Aggregation
ignores nonfinite direct duration samples rather than poisoning other workers'
values. Worker reporting returns before JSON encoding when no receiver exists.
The existing schema version and fixed keys remain unchanged. The projection
has bounded work independent of the size of an externally supplied label map;
matched export cost is still measured separately.
