Native supervision, autoscaling and worker recovery
===================================================

Responsibilities of the master
------------------------------

The native `Supervisor` is a *process-lifecycle owner*, not an HTTP
request dispatcher. It launches configured worker groups, receives
readiness and lifecycle notices, tracks current PID/generation by slot,
responds to signals, applies restart budgets, performs rolling reload
and retires workers under graceful and forced stop rules.

A host-owned runtime is different. Under FPM, RoadRunner, FrankenPHP
or Swoole the host may own worker processes or the reactor. Do not
start Runwire's native prefork supervisor inside a host request merely
to obtain autoscale behavior.

Starting a worker group
-----------------------

The public `WorkerGroup` constructor accepts `name`, `count`,
`bootstrap`, `restartPolicy`, `recyclePolicy`,
`admissionPolicy`, `privilegeDropPolicy`, `automaticReady`,
`readyTimeoutSeconds`, `shutdownTimeoutSeconds`,
`reloadable` and `role`. The bootstrap callback receives a
`WorkerContext`.

.. code-block:: php

   <?php
   use Infocyph\Runwire\Supervisor\Supervisor;
   use Infocyph\Runwire\Supervisor\WorkerContext;
   use Infocyph\Runwire\Supervisor\WorkerGroup;

   $supervisor = new Supervisor();
   $supervisor->group(new WorkerGroup(
       name: 'worker-jobs',
       count: 2,
       bootstrap: static function (WorkerContext $context): void {
           $context->ready();
           while (!$context->stopping()) {
               usleep(20_000);
           }
       },
       automaticReady: false,
       shutdownTimeoutSeconds: 10.0,
   ));
   $supervisor->run();

This is a minimal worker-lifecycle example, **not** a recommended busy
polling production job loop. Real asynchronous workers should integrate
a loop, stop wake stream, periodic timers and bounded work queues. The
native smoke fixtures include this lifecycle in an independently
forked process; they require PCNTL/POSIX and must never run under an
ordinary web request.

Readiness and generation handoff
--------------------------------

Master process and child process have different ownership rules.
A child signals readiness only when its application, listeners and
required dependencies have started. The master tracks a current worker
PID for each group slot, with distinct generation identifiers.
Starting a replacement process is not sufficient to promote it; a
readiness timeout must produce an observable failure.

On rolling reload, the master starts replacement generation workers,
waits for readiness, then retires old workers. The old generation may
continue serving accepted work during the overlap, but a new generation
must not make two workers simultaneously claim the same *current*
slot. Limit surge and stop deadlines according to policy.

Restart, recycle and shutdown
-----------------------------

.. list-table:: Action, intention and guarantee boundary
   :header-rows: 1
   :widths: 22 38 40

   * - Action
     - Expected behavior
     - Failure semantics
   * - Worker crash/SIGKILL
     - Reap and conditionally restart within budget
     - In-flight work can be lost; not graceful
   * - Controlled recycle
     - Replace an aging/unhealthy worker with readiness handoff
     - Bounded grace then forced retirement
   * - Rolling reload
     - Start new generation and drain old
     - New generation must be ready first
   * - Graceful stop
     - Stop accepting then drain
     - Completes admitted work only within deadlines
   * - Force stop
     - Signal termination/kill promptly
     - Aborts remaining sessions and background work
   * - Restart budget exhaustion
     - Stop uncontrolled crash loops
     - Surface failure; do not spin forever

The `RestartPolicy` bounds restarts and backoff. The
`ReloadPolicy` controls replacement readiness and safe handoff.
The `WorkerRecyclePolicy` can limit request count, uptime and memory.
The `SupervisorEventType` catalog provides granular lifecycle events.
See :doc:`runtime-lifecycle-3.0` for owner responsibilities and
inspect the public policy and event declarations for exact signatures.

Opt-in consecutive restart budgets
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The default remains a group-wide rolling time window and exponential
backoff. Existing constructor arguments and exception catch types remain
valid. A queue-worker application can instead opt in to independent
per-slot consecutive crash accounting and linear delay:

.. code-block:: php

   use Infocyph\Runwire\Supervisor\Enum\RestartBudgetMode;
   use Infocyph\Runwire\Supervisor\Enum\RestartBackoffMode;
   use Infocyph\Runwire\Supervisor\RestartPolicy;

   $policy = new RestartPolicy(
       maxRestarts: 5,
       initialBackoffSeconds: 0.25,
       maxBackoffSeconds: 1.25,
       budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE,
       backoffMode: RestartBackoffMode::LINEAR,
   );

Each stable slot may reserve five consecutive crash restarts. The sixth
unplanned failure exhausts that slot's budget. No wall-clock or rolling
window expiration applies to the consecutive mode. Linear delay is
initial delay multiplied by the attempt, capped at the configured maximum.
Zero budget prohibits crash restarts; zero delay schedules them without
a backoff delay.

A current child explicitly calling ``WorkerContext::requestRecycle()``
and completing cleanly resets its own streak if it has no overlapping
replacement or predecessor. Readiness alone, unplanned returns, crashes,
forced exits, failed replacement startup, administrative reload and
scale-in/out do not reset the streak. Stable slot IDs retain their streak
across administrative scale changes. Public cumulative restart counts and
reason counters are not reset. Do not use ``exit()`` or arbitrary signals
as substitutes for the explicit recycle contract.

Fatal failure reporting
~~~~~~~~~~~~~~~~~~~~~~~

The exception class and existing message/code/previous constructor are
unchanged. Use nullable typed metadata instead of parsing message text:

.. code-block:: php

   use Infocyph\Runwire\Exception\SupervisorException;
   use Infocyph\Runwire\Supervisor\Enum\WorkerExitReason;

   try {
       $supervisor->run();
   } catch (SupervisorException $failure) {
       if ($failure->reason === WorkerExitReason::RESTART_BUDGET_EXHAUSTED) {
           // The fatal failure identifies the affected group and slot.
           $group = $failure->group;
           $slot = $failure->slot;
       }

       throw $failure;
   }

A failed overlapping replacement may exhaust a budget while the current
worker remains serving. Such a recoverable event increments the existing
reason counter but does not throw a fatal exhaustion exception. Counters
alone cannot distinguish a fatal failure from a rejected replacement.

Parent lifecycle and bounded shutdown
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The caller can register a bounded parent-loop timer for lease renewal or
stop polling; cancel that timer when stopping and in its own finalization.
Call ``Supervisor::stop()`` for cooperative drain, not the event loop's
``stop()`` directly. A parent timer callback that must drain gracefully
should capture its own failure, cancel its timer, request supervisor stop,
then rethrow the captured failure after ``run()`` returns. Uncaught callback
failures terminate supervision and trigger bounded forced cleanup.
The supervisor does not treat idle polls as completed requests or provide
a queue lease/settlement guarantee.

The supervisor tracks only owned child PIDs and cancels pending restart
timers on stop. If child notifications are lost, shutdown-only polling
continues through the configured maximum group grace plus one second,
then bounded forced cleanup waits at most another second under normal
kernel scheduling. A force request shortens rather than extends the
deadline. Arbitrary user callbacks or blocked kernel operations cannot
be preempted by an event-loop deadline; unreaped children are reported
as failure rather than a successful shutdown. The parent restores its
signal handlers and preserves the originating exception during cleanup.

Autoscaling is real native process scaling
------------------------------------------

The native supervisor drives physical scale-out and scale-in, not merely
calculating a target. Its `SupervisorAutoscaler` internal coordinator
samples policy metrics and can fork additional child workers or retire
surplus slots through the parent. It rejects invalid samples rather
than inventing a healthy workload signal.

Use a monitored `AutoscalePolicy`, not an unbounded auto-increment.
The sample callback returns:

* `cpuRatio`: finite fractional CPU utilization;
* `queued`: nonnegative pending work count;
* `successfulRps`: successful request completions per second;
* `p99Milliseconds`: finite response-tail latency.

.. code-block:: php

   <?php
   use Infocyph\Runwire\Supervisor\AutoscalePolicy;

   $policy = new AutoscalePolicy(
       minWorkers: 2,
       maxWorkers: 4,
       scaleOutQueueDepth: 8,
       sampleSeconds: 2.0,
       cooldownSeconds: 6.0,
   );

   // Only after group 'worker-jobs' has been registered:
   $supervisor->autoscale(
       'worker-jobs',
       $policy,
       static fn(): array => [
           'cpuRatio' => 0.10,
           'queued' => 0,
           'successfulRps' => 0.0,
           'p99Milliseconds' => 1.0,
       ],
   );

The callback here returns illustrative constant telemetry, **not** real
production instrumentation. Constant low values can cause scale-in;
feed a real bounded metrics provider, ensure its sampling window is
long enough, and avoid mixing cumulative counters with rates. Missing
telemetry should leave the system safe, not trigger arbitrary kill/fork.

Hysteresis and cooldown
-----------------------

Memory-aware admission clamps the proposed expansion before a pressure
vote or cooldown is committed. A denied expansion resets its pressure
votes without consuming cooldown; an admitted partial expansion starts
the normal cooldown. Memory headroom alone never requests scale-in.

All memory-aware groups within one supervisor share estimated costs of
newly admitted slots. Reservations remain through startup, replacement,
and drain until the slot has one serving owner or is removed and reaped.
Reconciliation precedes the next headroom observation. Supply fresh
headroom for the same shared budget, without subtracting Runwire's
reservations yourself. This is conservative admission for autoscale
expansion, not an OS memory guarantee: legacy CPU-only groups, other
supervisors, manual reloads and ordinary crash replacement are not
covered by this estimate.

The controller uses repeated high/low pressure windows and monotonic
cooldown to prevent oscillation. Scale-out and scale-in must remain
bounded by the configured min/max and maximum step. A fixed operator
override intentionally takes precedence inside its permitted range.
Graceful scale-in must retire workers without admitting replacement
work into a conflicting current-owner slot.

Independent native tests verify real worker transitions,
SIGKILL recovery, concurrent autoscale and reload, exact HTTP
completion counts, and no back-to-back cooldown flapping.

Worker-owned background resources
---------------------------------

`WorkerContext` exposes explicit ownership methods for connections,
dialers, DNS/Happy Eyeballs dialers, pools,  process
executors. It also offers `every()` for periodic tasks and
`spawnBackground()` for worker-owned coroutines.

Resources owned by one request need not survive that request, but
worker-owned background tasks may continue until worker drain.
During stop, reject new background submissions, cancel periodic
callbacks, complete or cancel pending I/O, and preserve a stop
notification even when one cancellation observer throws.
Do not close a Swoole-owned loop from a worker whose loop does not
belong to it.

Diagnostics and operational decisions
-------------------------------------

`Supervisor::status()` returns a structured snapshot, including live
workers, generations and pending restarts. The application should
record worker events and expose alarms for:

* repeated crash/restart and restart budget exhaustion;
* failed ready handshake or prolonged reload;
* worker count stuck outside desired min/max;
* unexpectedly high pending dial/executor/connection counts;
* frequent recycler activity, retained sockets and RSS growth;
* timeouts between stop request and confirmed child reaping.

Never report **zero errors** solely from a final empty worker map:
the system could have lost admitted work before shutdown. Check
client-level correctness as well.

Validation before production
----------------------------

.. code-block:: console

   php tests/smoke/native_supervisor_smoke.php
   php tests/smoke/native_supervisor_fault_smoke.php
   php tests/smoke/native_concurrent_fault_smoke.php
   php tests/smoke/native_supervisor_soak.php
   php tests/smoke/native_autoscale_http_traffic.php

These tests use real Linux/POSIX processes and do not run under FPM.
They verify specific worker behavior, not sustained production readiness. The native
20–120 second gates are not a substitute for an independent
1,800-second release soak. See :doc:`performance-qa-handbook-3.0`
for this distinction and :doc:`production-operations-3.0` for a
safe restart playbook.


Autoscale decisions: a worked operational example
-------------------------------------------------

An autoscale policy is only a set of *thresholds*. Worker growth
requires the native supervisor, a registered worker group, live
sampler data, spare process capacity and a real running event loop.

.. code-block:: php

   <?php

   declare(strict_types=1);

   use Infocyph\Runwire\Supervisor\AutoscalePolicy;

   $policy = new AutoscalePolicy(
       minWorkers: 2,
       maxWorkers: 8,
       scaleInCpuRatio: 0.30,
       scaleOutCpuRatio: 0.75,
       scaleOutQueueDepth: 32,
       sampleSeconds: 5.0,
       cooldownSeconds: 20.0,
       maxStepPerWindow: 1,
   );

**When to scale out:** a stable high-CPU or queued-work/p99 signal
persists across the configured sample window and cooldown, while
existing workers can no longer absorb admitted work. **When to
scale in:** low sustained pressure *and* no outstanding generation
or drain restrictions. This is a policy-construction example;
``new AutoscalePolicy`` alone never creates or retires processes.

Never feed constant metrics (e.g. zero queue) into production
``Supervisor::autoscale()``. Gather actual bounded CPU ratio,
queued jobs, successful RPS and p99 from the same worker group and
sampling window. Confirm PID/generation reaping and client-level
response completion during forced failure. On FPM/RoadRunner/
FrankenPHP, configure autoscale in the host's process manager
instead. See :doc:`production-operations-3.0`.

Control socket ownership
------------------------

The control endpoint relies on Unix filesystem permissions; a runtime ID
prevents stale-instance commands but is not a secret or authentication
token. Deploy it in an operator-owned, non-hostile directory with one
binder per path. Configured permissions constrain the socket's initial
bind mode before the exact mode is applied, and the caller's umask is
restored. Stale cleanup accepts only a refused connection and an
unchanged socket device/inode; symlinks, ordinary files and ambiguous
connection failures are rejected. Cleanup never intentionally removes a
different entry. This is not an atomic dirfd-based defense against an
attacker concurrently replacing directory entries; restrict directory
write permissions and serialize binders.

Synchronous lifecycle observers
-------------------------------

Lifecycle callbacks run synchronously in the supervisor. A spawned
worker's current slot is published before its spawn notification.
A manual recycle notification is non-reentrant: nested recycle calls
are rejected and the original action rechecks shutdown, reload and
worker ownership before forking. Readiness notification cannot promote
a worker retired by a callback. If a spawn observer initiates shutdown,
startup does not register additional periodic observation sources.

Autoscale observation ownership
-------------------------------

Observation timer admission is transactional. A failed registration
rolls back prior handles; shutdown revokes sampling authority before
attempting every cancellation and retains failed handles for retry.
A sampler that initiates shutdown or reload cannot authorize a new
resize from its now-obsolete observation. Native child creation also
refuses admission after shutdown.

Reactor watchdog
----------------

``Supervisor::watchdog($group, $heartbeatSeconds, $timeoutSeconds)`` is an
opt-in native supervisor policy for reactor-driven workers. The worker sends
a bounded heartbeat through its existing lifecycle channel on the owning
loop; the master checks serving, non-retiring workers independently. Missing
heartbeats mark the worker unhealthy and terminate it, using the ordinary
crash restart budget. ``watchdogTimeouts()`` exposes a separate saturating
count. An interrupted master tick defers checking for a poll opportunity.
Startup uses the existing readiness deadline; drain stops both heartbeat and
watchdog timers. No extra timers are registered when disabled.

Only enable this for groups that attach and regularly drive their worker
loop. Choose a timeout above maximum expected callback stalls and scheduling
jitter (at least three heartbeat intervals); a blocked reactor or blocked
lifecycle channel can trigger a forced termination. This is not a request
deadline, hard real-time guarantee or hosted-runtime watchdog. The existing
restart budget remains authoritative.

A reload owns topology changes until its synchronous completion notification
returns. Status still reports the completed generation as not reloading during
that notification, but nested reload requests are coalesced and recycle/scale
admission is fenced. Shutdown during a readiness/completion notification revokes
queued reload authority; an interrupted pump cannot announce stale completion.

Native attachment teardown
--------------------------

HTTP, framed stream and datagram worker loops share primary/secondary
shutdown failure resolution. Portable native shutdown attempts all attached
workers and contexts in reverse order. A rejected stop watcher cancellation
does not skip listener and application cleanup; a retained attachment handle
can retry unfinished cancellation without repeating application shutdown.

Established connection retirement closes the native stream and notifies close
observers even when cancellation of a reactor handle fails. This releases
outbound descriptor reservations after the socket is closed, rather than
leaking reservations behind a terminal connection state. The first failure
remains observable, failed loop handles can be retried, and cancelled idle
and lifetime callbacks cannot rearm or change the close reason.

TLS readiness revokes callback authority before attempting independent watcher
and deadline cancellation. A failed readiness retirement cannot publish a
successful handshake; failure completion retains socket-close ownership and
unresolved handles remain retryable. This applies to server and client TLS.

TCP, UDP and Unix listener shutdown now revokes admission before attempting
watcher retirement, closes the native listening socket even on cancellation
failure and retries retained handles. TCP pending TLS cancellation is attempted
independently; Unix worker close retains its original no-unlink authority on
retry. The original reactor failure remains observable.

Exited child retirement independently closes the lifecycle stream, cancels
readiness and escalation timers, and retains rejected handle ownership by
record identity for final retry. A stale callback cannot operate on a later
child that reused the PID. An unresolved retirement fault stops supervision
rather than admitting a replacement with uncertain loop ownership.

Crash-loop qualification includes a real repeated fork/reap regression with
bounded exponential restart delays, exact attempts and exit reason counts,
and zero retained child or loop handles after budget exhaustion. Scheduling
jitter may extend restart intervals; the backoff is a minimum delay, not a
hard real-time upper bound on actual process creation.

Control-server shutdown revokes supervisor command authority before closing
the listener and attempting every active connection retirement. One rejected
reactor cancellation cannot preserve the listening pathname or skip another
connection. Failed close ownership remains available for retry.

Worker-owned outbound connections, dial attempts and pools revoke their
logical admission before native retirement. Failed reactor cancellations
retain their resource owner for a later explicit worker close; already
closed connections retry only remaining native handles, without redispatching
close notifications. A persistent unresolved owner is reported as a shutdown
failure, not successful cleanup. Active pool leases remain caller-owned.

The combined worker retirement regression exercises simultaneous periodic,
connection and pool cancellation failures: independent resource owners
continue cleanup, application callbacks settle once, and explicit close
retries unresolved native handles. This development test does not replace
independent platform and real-host shutdown qualification.
