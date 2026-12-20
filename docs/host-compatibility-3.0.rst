Host and runtime capability matrix
==================================

Runwire supports multiple host-owned and native execution modes.
The host determines worker and reactor ownership, while PHP extensions
and permissions determine optional protocol support.

Host deployment and resource ownership
--------------------------------------

.. list-table:: Verified capabilities and explicit limitations
   :header-rows: 1
   :widths: 18 35 47

   * - Execution host
     - Verified existing capability
     - Ownership and portability limitations
   * - Native Select loop
     - TCP, HTTP/1.1, HTTP/2, bounded worker I/O, and request scopes verified on PHP 8.4, 8.5 and 8.6 in the exact-source native CI matrix
     - Prefork/supervision requires PCNTL and POSIX. Without those extensions, use the supported single-process mode.
   * - Optional ext-event loop
     - ext-event accelerated acceptance and HTTP/1 worker byte-budget tests on PHP 8.4, 8.5 and 8.6
     - ext-event is optional and not required for install. Accelerated CI passing does not certify every protocol/host combination with ext-event.
   * - PHP-FPM
     - Actual FastCGI requests through host-owned PHP 8.4, 8.5 and 8.6 processes, verified on the exact source SHA
     - Request scopes end with the request; no assumption of inherited persistent application connections or background I/O.
   * - FrankenPHP worker
     - Real FrankenPHP workers and separate request contexts verified on PHP 8.4, 8.5 and 8.6
     - Worker lifetime differs from request lifetime; socket/file reuse must have an explicit surviving owner.
   * - RoadRunner worker
     - Real RoadRunner PHP 8.4, 8.5 and 8.6 workers handle multiple distinct requests with persistent worker identity
     - The server owns request dispatch. Persistent pooled outgoing file/socket resources require explicit surviving worker ownership and cleanup.
   * - Swoole and OpenSwoole
     - Live Swoole/OpenSwoole reactor tests on PHP 8.4 and 8.5; PHP 8.6 is covered by OpenSwoole
     - Do not start or terminate another reactor for one request; use the host adapter and its cancellation owner. Swoole 6.2.6 cannot build against PHP 8.6; this upstream combination is excluded until a compatible release exists.
   * - Portable PHP CLI without PCNTL
     - Select-based transport and TLS-dependent paths tested without fork/signal functions
     - No prefork or signal-driven autoscaling promise; subprocess file/DNS work separately requires proc_open and process-pipe support.

Swoole-family HTTP normalization
--------------------------------

Runwire disables the native cookie parser and preserves raw Cookie bytes on
the verified HTTP/1.1 host path. When a host exposes a list of raw Cookie
fields, Runwire joins them in order with a semicolon and a space.

Raw Cookie availability over HTTP/2 depends on the extension. Swoole 6.2.3
and 6.2.6 consume Cookie fields in their HTTP/2 parser even with native
cookie parsing disabled. Use HTTP/1.1 on those builds when the application
requires raw Cookie headers. A parsed cookie map has already lost the
original wire representation.

The host response adapter supplies a nonempty reason phrase for final
status codes, including application-defined codes such as 419. The
application owns cookie interpretation and response policy.

Hosted producer cancellation
----------------------------

The Swoole-family response adapter treats an observed native write or end
rejection as a terminal transport failure for that request. The writer returns
``CLOSED`` and signals ``TRANSPORT_CANCELLED`` on the request context, without
cancelling sibling requests. Native ``isWritable()`` alone is not a reliable
remote-disconnect notification: real TCP reset probes returned true while
subsequent writes and end returned false. This is cooperative cancellation at
an observed transport operation, not asynchronous detection while a producer
is suspended or computing without transport interaction. Producers must honor
write results and cancellation checkpoints.

FrankenPHP observes PHP's native connection-aborted flag after response writes
and end, and cancels the bound request on an observed abort. The default
adapter temporarily enables ignore_user_abort during request handling so PHP
cannot skip request cleanup on a detected disconnect; it restores the prior
setting in a finally block. No additional flush or polling is performed by
Runwire. Buffered output and disconnects without further transport activity
are not guaranteed to be detected. Custom writer factories keep their own
transport policy. PHP-FPM remains unchanged.

RoadRunner uses the upstream stream-mode worker contract for multi-write
responses when the installed HTTP worker supports it. A confirmed StreamStop
is acknowledged once using the upstream protocol, and closes only the bound
request with TRANSPORT_CANCELLED. One-shot responses retain the ordinary
response path. With blocking relays, stop notification is cooperative and
depends on the upstream stream handshake; very short streams may complete
before a stop is observable. Custom sessions without the stream contract
retain their own behavior. No raw relay polling or asynchronous disconnect
promise is made.

Transport and workload features
-------------------------------

.. list-table:: Protocol and I/O maturity
   :header-rows: 1
   :widths: 24 36 40

   * - Feature
     - Available capability
     - Limits and prerequisites
   * - HTTP/1.1 and HTTP/2 servers
     - Existing request contracts and server regressions; independent H2 reference
     - Release throughput, full hostility matrix and cross-protocol churn remain gated
   * - HTTP clients
     - Verified H1/H2 clients with independent protocol acceptance
     - Explicit scoped H1/H2 pooling and independent protocol acceptance; host-specific qualification and release benchmarking remain separate
   * - WebSocket
     - Native inbound H1, outbound H1 ws/wss and opt-in inbound and outbound H2 WebSockets
     - Native server and verified outbound H2 support explicit RFC 8441; ext-zlib supports opt-in deflate; host-managed response writers have no native upgrade capability
   * - Streaming HTTP content coding
     - Explicit gzip, Brotli and Zstandard policy for H1/H2
     - Gzip uses zlib. Brotli and Zstandard use optional streaming encoders and require the matching optional native codec for bounded decoding.
   * - Asynchronous file I/O
     - Bounded off-loop operations, exclusive persistent worker handles, descriptor copy, opt-in same-directory replacement, native file fsync and scoped chunk adapters
     - Requires CLI/process pipes and qualified host filesystem; no race-free sandbox, directory durability, native kernel AIO or final throughput certification
   * - Autoscaling
     - Real native fork/retire autoscale, crash restart, readiness and rolling generations
     - Native scaling, tested with mixed worker/resource workloads

Native supervision, recycling and autoscaling
---------------------------------------------

The native supervisor uses bounded worker groups and a deliberately explicit
lifecycle. The existing Supervisor and WorkerGroup APIs select a fixed worker
count; the native runtime also supports CPU/queue/p99-driven automatic
scaling with real scale-out and graceful scale-in.

* RestartPolicy limits restarts in a sliding window and applies bounded
  exponential backoff. Exhaustion is terminal rather than an infinite crash loop.
* ReloadPolicy controls replacement surge, minimum availability, readiness
  timeout and graceful drain. A new generation must be ready before retiring
  the previous healthy workers.
* WorkerRecyclePolicy can bound request count, lifetime or memory, with jitter
  to avoid synchronized replacements. Zero thresholds disable those triggers.
* Supervisor status, worker lifecycle events and group admission expose
  explicit operational control. A stopped request does not gain permission to
  leave an orphaned outgoing connection or executor job.

.. code-block:: text

   Native PCNTL/POSIX owner
     |
     +--> Supervisor --> WorkerGroup count / restart budget
             |                  |
             |                  +--> readiness / generation rotation
             |                          |
             |                          +--> old generation drains
             |
             +--> status and lifecycle events
             +--> bounded recycle triggers
             +--> stop / terminate child process tree

Portable PHP without PCNTL cannot fork or install native signal handlers.
PHP-FPM, FrankenPHP, RoadRunner, Swoole and OpenSwoole already have host
process/reactor lifecycle managers; Runwire request adapters must use their
native ownership instead of attempting a second fork supervisor in-process.
Worker-owned pools may survive requests **only** after explicit ownership
handoff, with cleanup performed by the surviving host/worker owner.

Native supervision tests cover crash restart, bounded backoff, generation
rotation, mixed real H1/H2/TCP/UDP stop-during-traffic, actual native
autoscale and process-tree cleanup. Use the native supervisor smoke tests and sustained resource benchmarks
to validate scaling and process-tree cleanup in your environment.

Proof boundary and operator guidance
------------------------------------

The GitHub Actions workflows document each tested source SHA. PHP 8.4,
8.5 and 8.6 are verification targets. Final 4.0 certification requires
successful exact-source jobs; historical runs cannot certify the new major.

* Security & Standards: PHPForge Pest, code-style, analyzers and benchmarks.
* Portable Native: PHP 8.4/8.5/8.6 CI coverage without PCNTL, optional OpenSSL negative cases, and ext-event accelerated checks on each version.
* Real Hosted Runtime Acceptance: actual FPM, FrankenPHP worker and RoadRunner request sequences on the supported PHP version matrix.
* Swoole/OpenSwoole Coroutine: live host reactor and outbound socket verification.
* Documentation and Release Candidate: strict Sphinx pages and standalone package archive installation.

Host capability claims must be verified against the deployed source,
PHP extensions and actual worker lifecycle. Do not assume that supporting a host implies that
all protocol clients, optional extensions, async disk features or worker
autoscaling are available on that host.

Native autoscale policy (implemented on capable native hosts)
-------------------------------------------------------------

``Supervisor\AutoscalePolicy`` is a native worker scaling policy, integrated
with the running Supervisor and its worker generation lifecycle. Its defaults bound workers to 1..8,
CPU scale-in below 30 percent, scale-out above 75 percent, queue depth 16,
p99 threshold 250 ms, and low successful RPS at 1/s. Samples span 10 seconds,
cooldown at least 30 seconds, and changes at most one worker per window.

An operator-supplied fixed worker count within configured bounds overrides
both effective minimum and maximum. All CPU/latency/rate inputs must be
finite, with strictly ordered hysteresis thresholds; cooldown must be at
least one sample window. Host-owned process managers never inherit these
native worker policies. Automated decisions, readiness and graceful
scale-in can be tested with live worker samples; a load soak does not
prove compatibility with unsupported hosts.

Pure autoscale decision model and native integration
----------------------------------------------------

``Supervisor\AutoscaleDecisionEngine`` computes a bounded desired worker
count from one CPU/queue/successful-RPS/p99 observation and a policy. It
refuses missing or non-finite inputs, applies fixed operator overrides before
cooldown, honors lower/upper limits and restricts steps. Scale-out is
suggested for queue or active-request pressure; scale-in requires an empty
queue and both low CPU and low successful RPS. Hysteresis and cooldown
prevent rapid oscillation when signals cross thresholds.

The decision function itself remains pure: it does not directly fork
or terminate workers. The native Supervisor now consumes controller
observations and performs real bounded spawn/retire and readiness/drain.
Host-owned runtimes still do not inherit those process controls.
For production, verify autoscale decisions, readiness and graceful drains
under representative traffic.


Optional PSR-7/17 interoperability boundary
-------------------------------------------

`Interop\\Psr\\PsrMessageBridge` can exchange validated header metadata,
construct bodyless PSR-7 requests and construct PSR-17 response metadata
when the caller installs the standard `psr/http-message` and
`psr/http-factory` packages. These are **suggested** dependencies,
not required runtime packages. A PSR stream's `read()` may block,
so the adapter fails closed on nonempty or unbounded request bodies;
it never reads PSR stream bodies on the Runwire reactor.

An opt-in bounded `Interop\\Psr\\PsrMiddlewareAdapter` also runs a PSR-15
middleware stack on **host-owned synchronous request boundaries only**,
with explicit request/response ownership and a 32-middleware cap.
Do not invoke arbitrary synchronous PSR middleware from native Runwire
reactor callbacks. A synchronous PSR-18 HTTP client is **not** provided;
that contract requires a separate off-loop, transport and body-stream
integration with its own acceptance suite.
`tests/PsrMessageBridgeTest.php` uses an independent Nyholm PSR-17
implementation as an optional interoperability test fixture.


A decision walkthrough for native versus hosted PHP
---------------------------------------------------

**Example A: standalone CLI daemon.** Choose native runtime only when
the process may bind listening ports and own its event loop. If PCNTL
is missing, use portable single-process mode rather than pretending
there is a prefork supervisor. Run
``tests/fixtures/portable_native_acceptance.php`` for a real peer.

**Example B: PHP-FPM HTTP request.** FPM owns the worker process and
reuses it according to its configured lifecycle. A Runwire callback
must finish or cancel request-scoped resources; do **not** start a
second long-running native master inside a request handler.

**Example C: RoadRunner/FrankenPHP.** Host workers are long-lived,
which makes request-to-request state isolation important. Give
each accepted request an explicit scope, clean up resources on
completion and test multiple sequential requests on the same
host-owned worker.

**Example D: Swoole/OpenSwoole.** The host's reactor is the event
owner; attaching a competing loop or closing an external reactor
from a Runwire callback violates ownership. Run the dedicated
Swoole/OpenSwoole interoperability workflow.

**Limitations:** host compatibility is not proof of background-process permissions. Compare actual extension
availability, response semantics and worker ownership per host
rather than copying a native deployment recipe into FPM.

Each FrankenPHP worker turn admits at most one synchronous host callback.
A duplicate or retired callback cannot dispatch another request or increment
recycle accounting. A callback failure contained by the host is still
reported to the driver before it can reuse the application. Native request
cancellation remains cooperative at transport activity and checkpoints.

Native PHP dispatch owns the output stream independently of the application
response callback, closes it even when application handling fails before
normal response completion, and restores the prior user-abort policy.
Only the exact HEAD method suppresses response content at the Runwire layer.
The FastCGI qualification asserts host-exposed POST body, status, length,
HEAD suppression and ordered repeated Set-Cookie fields without pretending
that PHP-FPM exposes raw request framing or inbound trailers.

Hosted header fidelity uses only the metadata actually provided by the host.
Swoole-family request adapters retain exposed list-valued fields and case
variants; raw Cookie fragments are joined with a semicolon, never reconstructed
from decoded maps. Response fields with the same name are passed as one native
array-valued header operation so the extension emits individual values rather
than overwriting earlier values. RoadRunner and native PHP already preserve
repeated response values. Hosted trailer capability remains explicitly absent;
raw fields consumed by a host cannot be recovered. Real-host probes assert
ordered repeated Set-Cookie and ordinary fields plus exposed raw cookie bytes.

Persistent-worker resource qualification
----------------------------------------

The live FrankenPHP, RoadRunner and Swoole-family lanes run the same 33-request
resource churn probe in one actual worker. Each turn validates a fresh
request ID, release of the previous context's weakly observed attribute,
exact prior completion count, a temporary file roundtrip, scoped socket
pool lease/reborrow/retirement, and zero remaining portable loop handles.
The existing FPM request-scope and RoadRunner strict descriptor tests remain
separate. Allocator and process FD series are reported, not represented as
complete host-native memory or kernel resource certification.

Synchronous host reset boundary
-------------------------------

The common lifecycle treats host-owned response completion as a synchronous
request boundary. A host callback cannot return with unsettled request-owned
work or silently fail to reach terminal response ownership. Such a turn
fences the application against reuse, cancels outstanding owned work and
retains admission until that work settles. A normally joined task remains
supported. Native asynchronous response ownership is unchanged. Cancellation
is cooperative; a noncooperative operation requires host worker retirement.

Host ownership selection
------------------------

A CLI SAPI is not by itself evidence of native runtime ownership: RoadRunner
workers also use CLI. An active hosted driver takes precedence, including for
explicit native or Swoole listener selection. Existing hosted Swoole may be
selected, but an installed extension cannot authorize a competing server in
another host. Standalone CLI can still explicitly launch Swoole or native.

Request-local Swoole coroutine handlers
---------------------------------------

Pass ``CoroutineRequestHandler::forSwoole($handler)`` to ``Runtime::serve()``
with the Swoole driver selected. The callback receives the request, writer,
coroutine scope and its Swoole loop. Use that loop for timers, the dialer and
outbound transports. Each request owns its scheduler and registrations.
The worker retains its reactor and owns the inbound transport. The handler
rejects a foreign context or inactive host coroutine before application work.
Close request-owned connections in a finally block. Do not retain this loop
in a worker-wide pool or start a second reactor.

FPM, FrankenPHP and RoadRunner keep their existing request and response
adapters. They do not expose this coroutine reactor contract.
