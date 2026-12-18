Runtime ownership and application lifecycle
===========================================

Why ownership matters
---------------------

A loop, listening socket, accepted connection, pending dial, TLS session,
HTTP stream, callback, coroutine task or subprocess executor must have an
identifiable owner. Without that, a late callback may operate on an already
closed handle, inherited fork children may cancel watchers belonging to
their parent, or graceful shutdown may abandon admitted responses.

Runwire separates four kinds of lifetime:

* **Runtime:** selected driver, listener binding, application lifetime.
* **Supervisor:** master process, worker groups, PID/generation bookkeeping.
* **Worker:** worker context, loop, owned connections and background jobs.
* **Request or task:** cancellation, deadline, response writer and child work.

The scope that creates a resource is normally responsible for cancelling
outstanding operations, consuming completion exactly once and releasing the
resource. An explicit handoff transfers this responsibility; handing out
a PHP stream handle without transferring its callback/watch ownership is
not a valid handoff.

Runtime entry points
--------------------

The public entry point is `Infocyph\Runwire\Runtime`. Its documented
method contracts include `create(?RuntimeOptions)`,
`listen(Server|StreamServer|DatagramServer)`, `run()`,
`stop(bool)`, `selection()`, `onEvent(callable)`,
`recycle(string, int)` and `reload()`.

.. code-block:: php

   <?php
   use Infocyph\Runwire\Runtime;
   use Infocyph\Runwire\Server;

   // Application-specific HTTP handler goes here.
   $server = Server::http('127.0.0.1:8080', $handler);
   Runtime::create()->listen($server)->run();

The handler above is intentionally supplied by the application. For a
self-contained HTTP fixture and its response-writer contract, use
`tests/fixtures/portable_native_acceptance.php` and
:doc:`inbound-handbook-3.0`. Request callbacks are not places to create
a new permanent reactor per request.

State transitions
-----------------

.. code-block:: text

   Runtime configured
      -> listener bound
      -> worker started
      -> application started
      -> ready/admitting requests
      -> drain requested / stop accepting
      -> outstanding admitted work completes
      -> coroutine/executor/socket cleanup
      -> worker exit -> parent reaps PID

   Unexpected child failure
      -> exit observed -> restart budget/backoff
      -> new generation ready -> resume admission

   Rolling reload
      -> launch replacement -> verify readiness
      -> retire old generation -> drain or forced stop at deadline

The parent must not declare a replacement ready merely because its PID
exists. Readiness, ownership and process reaping are independently
tracked; one worker slot must not have two *current* owners.

Graceful versus forced shutdown
-------------------------------

Graceful termination stops new admission before draining accepted work.
Native H2 sends GOAWAY and completes previously admitted streams subject
to protocol limits and a drain deadline.

Forced termination is different: SIGKILL, a cancelled deadline or an
operator force-stop can lose in-flight work. Configure supervisors and
load balancers for graceful handoff when correctness depends on
completion. Do not promise zero loss after a hard kill.

Stop processing needs a wakeup path even if one cleanup callback throws.
The worker's cleanup inventory includes pending DNS/dial racing, active
connections, pools,  background scopes, periodic timers,
process executors, signal/control watchers and IPC pipes. Independent
resources are retired even when one observer fails. A timer or watcher
that fails to cancel must remain available for a subsequent cleanup
attempt rather than being silently marked gone.

Fork and process ownership
--------------------------

A TCP listener bound *before* fork may be attached to an event loop in a
child worker, subject to the listener's intended prefork policy. Once
the listener or dialer has become active and PID-owned, a forked child
must not mutate the inherited parent's event loop, pending dial, pool,
session or connection state. Use fresh child-owned resources or a
deliberately supported prefork handoff.

Native checks exercise:

.. code-block:: console

   php tests/smoke/native_listener_fork_smoke.php
   php tests/smoke/native_dialer_smoke.php
   php tests/smoke/native_cleanup_fault_smoke.php
   php tests/smoke/native_supervisor_fault_smoke.php

These scripts require the capabilities stated by the test, including
POSIX/PCNTL for actual fork and signal scenarios. They are not intended
to provide production daemon startup scripts.

Application startup, request reset and shutdown
-----------------------------------------------

A long-lived worker needs application startup and shutdown hooks separate
from per-request cleanup. Persistent state may be shared intentionally,
but tenant/request identifiers, cancellation tokens, authentication
headers and response writers should not leak across requests. Host-owned
drivers may have one PHP process serving many requests; a request exit
does not imply worker exit.

Use the `RuntimeApplicationInterface` or application-factory contract for
lifecycle-aware integrations, and consult :doc:`host-compatibility-3.0`
for host-specific request ownership. Periodic and background work belongs
to the worker, not to a response writer that has already closed.

Failure semantics checklist
---------------------------

* Record the state reached at failure: unbound, connecting, TLS verifying,
  admitted, streaming, draining, completed or closed.
* Cancel timers and watchers that are no longer needed.
* Complete each public callback once. Do not emit a second completion
  from the cleanup path.
* Prevent inherited PID state from being used after fork.
* On shutdown, stop admission before draining and enforce a bounded
  graceful deadline.
* Keep the original error when cleanup also fails, and report any
  secondary failures separately.
* Do not retry a partially received non-idempotent response as if it
  had never been admitted.

Further reading: :doc:`concurrency-handbook-3.0`,
:doc:`supervision-handbook-3.0` and :doc:`troubleshooting-handbook-3.0`.

Optional cgroup memory-aware scaling
====================================

The native supervisor's explicit autoscale sampler can opt into memory
admission by returning both ``memoryHeadroomBytes`` and
``workerMemoryBytes`` alongside its existing CPU, queue, throughput and
latency measurements. The latter is an operator-supplied positive
estimate of incremental memory per worker, including any expected child
processes and reserve. Expansion is limited to the affordable number of
additional workers. Zero headroom permits no expansion; it does not
force worker termination. Once a group advertises memory measurements,
missing or invalid values invalidate subsequent observations rather than
silently reverting to CPU-only scaling.

``Infocyph\\Runwire\\Runtime\\CgroupMemoryPressureProbe::headroomBytes()``
returns the smallest finite ``memory.max - memory.current`` headroom
across verified conventional Linux cgroup v2 ancestors. It returns
``null`` when the hierarchy or counters cannot be verified or no finite
limit is visible. This is a periodic, non-atomic charged-memory sample,
not PHP heap, process-tree RSS/PSS or a guaranteed allocation. It does
not support arbitrary mounts or cgroup v1 pressure sampling. Sample
outside request hot paths and retain an operator safety reserve.
Separate worker groups can observe overlapping headroom; this option
does not reserve memory globally or guarantee avoidance of OOM.

Optional process-tree memory observation
----------------------------------------

``ProcessTreeMemoryProbe::sample($rootPid)`` observes a bounded Linux
process tree through procfs, returning a process count, summed RSS bytes
and summed PSS bytes when available. It validates PID, parent and process
start identities during and after the walk. Missing RSS, invalid
identity, repeated PID or exceeded process count yields ``null``
instead of a partial total. Missing or overflowing PSS leaves the RSS
sample available with a null PSS field. Use ``includePss: false`` for
RSS-only observations that avoid the more expensive smaps reads.

The observation is non-atomic and enumerates children of process leader
threads only. It cannot account for detached/reparented descendants,
children created by other threads or processes appearing after their
parent was enumerated. RSS counts shared pages repeatedly; PSS
apportions shared pages. Neither is equivalent to charged cgroup memory,
PHP allocator usage or a reservation. Keep sampling periodic and bounded;
do not run the tree walk on the request hot path. No automatic recycle
or scale-out decision is derived from this optional probe.

Native RSS-based worker recycling
---------------------------------

Call ``Supervisor::rssRecycle($group, $maxRssBytes)`` after registering
the named native worker group and before startup to enable soft RSS
recycling on Linux. The supervisor retains this policy across slot
resizes and replacement generations. Zero
disables it and registers no sampling callback. Once per second the
worker's attached event loop observes its own ``/proc/self/status``
VmRSS when ready and without an active tracked request. At or above the
limit it requests the existing orderly memory-limit recycle, preserving
the planned-recycle exit path. Missing/invalid readings do not trigger
recycling. The internal periodic-task name ``runwire:rss-recycle`` is
reserved when enabled, and draining cancels the periodic callback.

This is an opt-in process-local soft threshold, not a hard memory cap,
not the existing PHP allocator threshold and not tree RSS or cgroup
memory. A custom worker must attach and drive its loop and track active
requests for idle protection; uninterruptible or continuously busy work
can delay recycling. Set a threshold above baseline resident memory
to avoid repeated intentional recycling. Unsupported non-Linux
configuration is rejected. Host-owned adapters retain their existing
allocator and host-native recycling contracts.

Supervisor process-memory diagnostics
-------------------------------------

Call ``Supervisor::sampleProcessMemory()`` explicitly from the owning
native supervisor, outside request hot paths. The result contains
``total`` (the supervisor and visible descendants) and ``workers``
(a map keyed by currently owned child PID, including replacement and
draining generations). Both contain process count, RSS bytes and
nullable PSS bytes. The same bounded traversal attributes descendants
to their direct child subtree, so per-worker samples do not re-read
the entire tree. RSS-only sampling is the default for this diagnostic;
pass ``includePss: true`` to request proportional memory. A caller
can provide a configured ``ProcessTreeMemoryProbe`` to select the
process limit. Unavailable/incomplete observations or a missing owned
child return null, not partial totals. Unowned children can contribute
to the aggregate but are not mislabeled as workers.

Ordinary ``status()`` and control-plane requests do not trigger kernel
reads. The diagnostic does not reserve memory or automatically estimate
worker cost, and inherits the non-atomic leader-thread discovery
limitations of the process tree probe.

For periodic export, configure ``Supervisor::observeProcessMemory($observer,
$intervalSeconds, $probe, $includePss)`` once before startup. The callback
receives the same nullable snapshot as the explicit diagnostic, runs on
the supervisor loop (not a request worker), and must remain fast and
nonblocking. The default interval is five seconds; no timer or procfs
read is added when disabled. Sampling uses the same bounded traversal.
Unavailable data is exported as null. A thrown sample or exporter
exception is isolated and counted by
``Supervisor::processMemoryObserverFailures()``; subsequent observations
continue. Shutdown cancels the periodic owner before child teardown.
This does not add a metrics backend or guarantee complete OS accounting.

Request finalization preserves the original handler error if a late GC or
completion-observer step fails. Admission release and context completion
are independent of GC success; a failing cleanup step latches the application
unhealthy, prevents reuse and contributes to the existing lifecycle reset
failure list. A late cleanup-only failure counts as one failed request;
secondary cleanup failures do not double-count an already failed request.

Overload rejection reuses the first validated immutable response headers for
each HTTP protocol within an admission owner. HTTP/1 rejection retains
Connection: close; HTTP/2 never emits that connection-specific field.
Retry-After and exact rejection accounting are unchanged. Header construction
is lazy and adds no allocation to successful admission.

Worker diagnostics retain the existing event-driven monotonic reporting cadence
and forced startup/shutdown samples. Portable or closed workers without an
open supervisor channel still update local loop/queue metrics, but no longer
allocate an IPC snapshot or serialize a report that cannot be delivered.
The actual supervised reporting overhead remains subject to frozen profiling.

Boot and warmup are single-entry lifecycle phases. Recursive startup is
rejected; drain or shutdown initiated by a startup hook prevents later
warmup/readiness publication. Shutdown claims ownership before invoking
its drain hook, so a recursive shutdown cannot run shutdown hooks twice.
This applies to the common native and hosted application lifecycle.

For pressure-sensitive expansion, ``CgroupMemoryPressureProbe::pressureHeadroomBytes()``
uses the tighter of finite ``memory.high`` and ``memory.max`` across the same
verified hierarchy. The former is a reclaim/throttling boundary, not a hard
limit. Unknown or malformed thresholds return null; a reached threshold returns
zero. Existing ``headroomBytes()`` retains its hard-limit-only semantics.
Pass the pressure-aware result as ``memoryHeadroomBytes`` when opting in to
memory-aware autoscaling. Neither result guarantees allocation success.

``Supervisor::sampleAutoscaleMemory($group, $minimumWorkerBytes, $reserveBytes)``
returns both optional autoscale memory fields. Merge these into the existing
periodic CPU/queue sampler. The estimate is the largest observed visible
worker-subtree RSS in the group (including replacement/draining workers),
with a positive operator-supplied floor. A serving worker and complete bounded
observation are required. Headroom uses the pressure-aware cgroup probe minus
an explicit nonnegative reserve. Either unavailable measurement returns both
keys as null, retaining fail-closed opt-in. RSS can count shared pages more
than once; it is not a measured incremental cgroup charge or an OOM guarantee.
Use measured warmup/peak costs for the floor and reserve; independent live
qualification remains necessary.

Dynamic outbound descriptor accounting is opt-in through a shared
``Network\\OutboundDescriptorBudget``. Construct it inside the worker with
an explicit socket ceiling and additional descriptor reserve, call
``refresh()`` before use and periodically via the worker's timer owner, and
bind each numeric ``Dialer`` with ``withDescriptorBudget($budget)`` before
its first dial. Happy Eyeballs uses the same underlying dialer. Both pending
sockets and established connections consume reservations until closure; unknown
samples block new dials, and no per-dial kernel scans are introduced. The
existing native inbound startup ceiling remains unchanged. Reserve enough for
untracked descriptors and future inbound growth between samples; this is not
atomic OS enforcement and does not constrain unregistered third-party sockets.

Outbound descriptor reservations follow the actual native socket through a
verified original-target TLS upgrade, rather than the old cleartext connection
object. The reservation stays occupied during negotiation and transfers to the
new encrypted connection, or is released after a failed negotiation closes the
socket. A rejected old-connection retirement closes the detached stream.

Native topology startup rollback and shutdown preserve the first runtime
failure while retiring all bound listeners in reverse order. Runtime stop
attempts all active owners even if a host drain hook fails; portable native
stop attempts all attached handles before reporting a shutdown failure.

Host driver factory failure is included in the common application shutdown
boundary, even before boot. RoadRunner session acquisition and Swoole server
acquisition no longer bypass terminal application ownership on exception.

Closing an application before boot is terminal but does not invoke boot,
drain or shutdown hooks for resources that were never initialized. Both
pre-boot and post-boot shutdown reject subsequent explicit startup; repeated
shutdown remains idempotent. This protects factory-failure and stale-owner
paths across host and native lifetimes.

Native HTTP recycle grace deadlines are attachment-owned and cancelled when
the last connection drains or the attachment closes. Cancellation revokes
callback authority first and retains rejected handles for retry. Drain failure
attempts remaining sessions and forces cleanup rather than abandoning them.

Portable runtime startup latches stop requests during attachment creation and
never starts later attachments or the loop after that interruption. During
normal draining, poll and deadline cancellation are independent, and failed
drain timer registration stops the loop and preserves the primary error.
