Event loops, Fibers and structured concurrency
===============================================

Two complementary concurrency models
-------------------------------------

Runwire has callback-driven event loops and a Fiber-based coroutine
runtime. Both operate on explicit readiness and cancellation; neither
converts arbitrary blocking PHP functions into asynchronous work.

A loop callback should be short: consume ready bytes, enqueue bounded
work or schedule a continuation. The coroutine scope provides a way
to structure tasks so that parent cancellation and deadlines are
propagated to child operations. Coroutines are not OS threads.

Select and host-owned event loops
---------------------------------

`LoopInterface` expresses timers, deferral, readable/writable watchers,
cancellation, loop run and stop. `SelectLoop` is a portable option.
`LoopFactory` selects loop implementations subject to actual
capabilities. `SwooleLoop` adapts to Swoole/OpenSwoole ownership. A
host-owned reactor must not be closed as a side effect of finishing
one Runwire request.

Watchers are associated with the loop and process that registered
them. Forking after registering an active watcher does not transfer its
ownership to the child. Prefer worker-local loops for native
supervision. Clean up each registration on completion.

.. code-block:: text

   external ready socket/timer
          |
          v
   loop callback (short, bounded)
          |
          +--> update state and bounded queue
          +--> resume suspended Fiber task
          +--> register next watcher
          |
   request/task scope -> completion or cancellation -> cleanup registrations

Tasks and scopes
----------------

`CoroutineRuntime` runs a root callback and creates a
`CoroutineScope`; `Task` represents scheduled work. A scope can
spawn children, join them, cancel children with an explicit reason,
and register shutdown callbacks. `Future` and `Deferred` represent
single-completion result delivery.

Synchronization primitives include `Channel`, `Mutex`,
`Semaphore` and `Barrier`. Use bounded channels to apply producer
backpressure. Do not use a mutex to guard a blocking sleep or
filesystem call while expecting the event loop to remain responsive.

.. code-block:: php

   <?php
   use Infocyph\Runwire\Coroutine\CoroutineRuntime;

   $runtime = new CoroutineRuntime();
   $result = $runtime->run(static function ($scope): string {
       $scope->sleep(0.001);
       return 'completed';
   });

Here `sleep()` is coroutine scheduling, not `usleep()` in an event-loop
callback. See :doc:`coroutine-network-3.0` for ownership and callback
contracts; use the public PHP declarations for exact types.

Bounded task and future composition
------------------------------------

The scope supports four explicit composition patterns:

- ``map($values, $callback, $concurrency)`` processes a list of at most
  100,000 values with up to 1,024 cooperating workers (default eight).
  Results preserve input order, and the scope cancels and joins siblings
  if a worker fails. Existing scheduler and cancellation limits still apply.
- ``race($callbacks)`` runs one to 1,024 callbacks and returns or throws the
  first settled outcome. Losers are cancelled and joined before return.
  This is not a first-success race.
- ``awaitAll($futures)`` awaits a list of at most 1,024 existing futures in
  input order and throws an encountered failure in that order.
- ``awaitFirst($futures)`` waits for one of one to 1,024 existing futures
  and returns an array with ``index`` and ``value`` keys or throws the
  selected failure. Already completed inputs are considered in list order.

The future operations borrow existing futures on the same scheduler.
They release their observations when they return or fail, but do not
cancel the underlying work. The caller retains that ownership.
None of these operations creates OS threads or makes arbitrary blocking
PHP calls asynchronous.

.. code-block:: php

   use Infocyph\Runwire\Coroutine\CoroutineRuntime;
   use Infocyph\Runwire\Coroutine\CoroutineScope;

   $runtime = new CoroutineRuntime();
   $values = $runtime->run(static function (CoroutineScope $scope): array {
       return $scope->map([1, 2, 3], static fn(int $value): int => $value * 2, 2);
   });

If a host rejects the deferred notification of an unobserved child
failure, the scope falls back to immediate failure recording and sibling
cancellation. Normal deferred checks retain the opportunity for a caller
to observe the child failure explicitly.

Cancellation and deadlines
--------------------------

A timeout is not the same as cancelling a completed response. Track
which side requested cancellation, the active timeout and whether the
operation has already transferred ownership. Cancelling a DNS or TCP
dial before success must release pending sockets and timers. Cancelling
after handoff belongs to the new connection owner.

Deadline propagation should be monotonic and subordinate to the
parent's remaining budget. Child work must not outlive its request
scope unless an explicit worker-owned background handoff occurs.
Joining child tasks should capture failures and still retire sibling
resources.

Coroutine-local data
--------------------

`TaskLocal` and scope-local state are useful for tracing context,
tenant identification and request correlation. They are not substitutes
for authentication checks. Choose inheritance intentionally; a worker
background task should not accidentally inherit request secrets.
Clear context at request completion, especially under persistent
RoadRunner or FrankenPHP workers.

Waiting for network I/O
-----------------------

`Coroutine\Network\AsyncDialer` and
`Coroutine\Network\AsyncConnection` tie network operations to the
coroutine cancellation scope. Awaiting readability/writability does
not exempt an application from byte budgets: keep a bounded receive
buffer and terminate a peer that never completes a message.

Bounded asynchronous files
--------------------------

`Coroutine\Filesystem\ScopedFiles` uses the off-loop process executor
to supply task-owned file operations; `ScopedFileTransfer` manages
chunked transfers. Cancellation must retire outstanding file IPC jobs
before the owning worker exits. The implementation does not supply
kernel-native filesystem acceleration or crash-durable atomic
replacement.

Failure and resource discipline
-------------------------------

.. list-table:: Failure mode and required handling
   :header-rows: 1
   :widths: 38 62

   * - Failure
     - Response
   * - Child task raises
     - Record failure, cancel or join siblings according to scope policy
   * - Channel closes
     - Wake waiting senders/receivers; never silently drop unaccepted work
   * - Deadline expires
     - Cancel all registrations and surface terminal reason once
   * - Event loop is stopped
     - Close loop-owned watchers/timers before releasing resource handles
   * - Background task sees request exit
     - Transfer to worker scope explicitly or cancel it
   * - Process forks while task active
     - Reject inherited active executor/dialer/pool use; create child ownership
   * - Callback throws during cleanup
     - Attempt other independent resource retirement and report failure

Observe scheduling
------------------

`CoroutineDiagnosticsSnapshot` and loop diagnostics can help identify
suspension count, runnable backlog and unexpectedly retained watchers.
Sample ``CoroutineRuntime::diagnostics()`` on demand: active tasks versus
``maxTasks`` measures admission pressure; ``readyQueueDepth`` versus
``maxReadyBacklog`` measures queued resumption pressure. The lifetime
``readyQueueMaxDepth`` remains visible after the queue drains, while
``runnableTasks`` includes the running task and is not a queue length.
Suspended tasks are distinct from queued work. ``resumesTotal`` counts
scheduler dispatches, not completed requests, and saturates at the
integer ceiling. Sampling scans only the bounded active task map; it does
not register timers, retain tasks or collect per-task labels. No periodic
sampling is enabled by this API.
Track p99 *event-loop delay* separately from end-to-end request
latency. High per-callback CPU may starve all tasks even when the
network transport is nonblocking.

Reproduce scheduler behavior with focused tests and then real peers:

.. code-block:: console

   vendor/bin/pest tests/BatchLCoroutineSchedulerTest.php
   php tests/smoke/native_cleanup_fault_smoke.php

See :doc:`coroutine-network-3.0`, :doc:`filesystem-handbook-3.0`
and :doc:`runtime-lifecycle-3.0`.


A complete coroutine scheduling and cancellation exercise
---------------------------------------------------------

**What:** ``CoroutineRuntime`` runs a scope and permits cooperative
suspension. **Why:** a Fiber can pause without blocking an entire
reactor. **When:** use it for task composition whose operations
explicitly understand cancellation; ``sleep()`` here is the coroutine
scheduler's delay, unlike synchronous ``usleep()``.

Save as ``coroutine.php`` in the project root:

.. code-block:: php

   <?php

   declare(strict_types=1);

   require __DIR__ . '/vendor/autoload.php';

   use Infocyph\Runwire\Coroutine\CoroutineRuntime;

   $coroutines = new CoroutineRuntime();
   $result = $coroutines->run(static function ($scope): string {
       $scope->sleep(0.001);
       return 'completed';
   });

   if ($result !== 'completed') {
       throw new RuntimeException('Coroutine did not finish');
   }
   echo $result, PHP_EOL;

Run ``php coroutine.php`` and then the scheduler regression suite:

.. code-block:: console

   vendor/bin/pest tests/BatchLCoroutineSchedulerTest.php

**Cancellation decisions:** when a child scope is canceled, stop new
submissions and retire its watchers before the parent finishes.
Transferring a live network connection to another owner requires an
explicit quiescent handoff; merely disposing the Fiber adapter does
not transfer or close socket ownership. A thrown callback should not
leave unrelated requests suspended. Ordinary blocking disk, DNS and
sleep calls still block PHP unless delegated to the supported off-loop
executor or coroutine-aware operation.

Read :doc:`coroutine-network-3.0` for scoped sockets and adoption.

Timer precision and range
-------------------------

Native Select timers use checked integer monotonic nanoseconds. The optional
ext-event adapter checks absolute deadlines before registration and rearm,
and rounds positive sub-microsecond durations up to one microsecond.
Swoole/OpenSwoole rounds positive delays up to native milliseconds and
rejects integer conversion overflow before calling the reactor. Native
host range and scheduling resolution remain backend-specific. A rejected
ext-event repeat rearm retires the logical handle and propagates failure.
No backend promises hard real-time delivery.

Deadlock diagnostics
--------------------

When a standalone coroutine scheduler returns from its event loop with live
tasks, it captures its immutable aggregate diagnostics before requesting
cancellation. Catch ``CoroutineDeadlockException`` and inspect
``diagnostics()`` for runnable/suspended counts, ready backlog, loop handles
and configured capacity limits. The existing exception constructor and
``liveTasks`` property remain available. The snapshot contains counters only,
not task, Fiber, request, payload or callback references. This diagnoses
scheduler quiescence, not arbitrary blocking PHP calls or a host-owned loop
that has not returned; it does not establish a complete wait-for graph.

Multi-channel selection
-----------------------

``CoroutineScope::select()`` accepts a nonempty list of at most 1024 distinct
channels owned by the active scheduler. A case is ``['channel' => $channel]``
for receiving, or ``['channel' => $channel, 'send' => $value]`` for sending;
a null send is valid. The result contains the winning zero-based ``index``
and received ``value`` (null for a send). Already-ready cases use list order;
a closed case raises the channel's normal close error when encountered.
Blocked cases share one committed future and the existing FIFO waiter
limits. Losing cases do not consume or publish values. Cancellation before
commit, channel closure and partial registration failure remove all losing
registrations before return or throw. No helper Fiber, busy polling, detached
work or cross-scheduler channel selection is used.

.. code-block:: php

   $result = $scope->select([
       ['channel' => $incoming],
       ['channel' => $outgoing, 'send' => $message],
   ]);

Portable reactor fairness and budgets
--------------------------------------

SelectLoop::configureTickBudgets() configures deferred, due timer and
per-direction socket readiness work between 1 and 256 callbacks per turn.
Configure only while stopped. Defaults preserve the existing timer and
deferred limits; read/write each receive a separate bounded share. During
readiness overload, served registrations rotate to the tail so continuously
ready sockets cannot monopolize the first slots. Replacements registered
inside a callback cannot receive readiness from an older polling pass.
The optional ext-event and host-owned Swoole reactors retain their native
scheduling and do not expose this Select-specific tick policy. This is a
cooperative callback budget, not a CPU-time or hard-real-time guarantee.

Passive reactor starvation diagnostics
--------------------------------------

All existing adapters expose observed timer lateness and callback overrun
counters through LoopDiagnosticsSnapshot. Select samples every due timer
at actual dispatch, including later timers delayed by an earlier callback.
The Swoole bridge observes one-shot delay and repeating inter-delivery gaps
against native millisecond intervals, plus Runwire callback durations
(default 50 ms overrun threshold). Host callback durations are not a measure
of the whole host reactor's tick or a proof of host-wide starvation. No
extra watchdog timers, host ownership or idle wakeups are introduced.
Counters saturate at the platform integer ceiling. Passive diagnostics
cannot detect indefinitely blocked code until control returns, and timing
overhead must be included in final matched workload measurements.

The portable reactor fails explicitly when the actual native select call
reports its descriptor-set ceiling. The conservative connection limit is
not a promise that inherited file descriptor numbers fit FD_SETSIZE.
Select does not silently retry a permanent descriptor failure or change
backend ownership while running. Independent high-descriptor qualification
remains required on each supported platform.

Select timer compaction uses the existing live timer map and heap inventory
rather than a separate cancellation counter. Empty queues discard all
retired heap entries immediately. Under cancellation churn, retained heap
entries are rebuilt bottom-up in linear time; a popped executing repeat
is not reinserted until its normal rearm. Cancelled callbacks release their
owner immediately, even before compaction. Final matched churn measurements
remain required before claiming a performance improvement.

Idle reactors retain no periodic watchdog. Select rounds positive remaining
wait time up to native microseconds rather than polling at zero duration.
Swoole schedules one deferred host resume only when its bridge becomes
idle or is explicitly stopped; ongoing work does not enqueue redundant
idle checks. The existing Event base owns its native blocking wait.
Wakeup-count regressions cover the bridge; matched CPU and wakeup profiles
remain final qualification requirements.

Inactive registration cancellation is a constant-time logical map miss on
all existing adapters. It returns false without native delete/clear calls,
retaining user callbacks, or changing the current watcher on the same
stream. A live native cancellation failure is a separate retryable ownership
boundary, not an inactive handle. Backend conformance exercises repeated
inactive cancellation and replacement isolation.

The coroutine ready queue uses the existing bounded SPL FIFO and a task-ID
membership map. A task has at most one ready item, and dequeue removes
both references immediately. Churn regressions cover repeated saturation,
FIFO reuse, duplicate rejection, payload release and scheduler waves.
No tombstone-based queue or speculative alternative was introduced;
matched allocation and scheduling profiles remain release evidence.

Cancellation observation revokes its consumer and subscription before
retiring the native deadline timer. A rejected timer cancellation is
retried once; persistent rejection remains a reported failure with the
handle retained for explicit close retry. The cancellation notification
itself is attempted independently of native timer retirement. Permanent
backend failures during composite suspended-task settlement still require
independent lifecycle qualification.

Semaphore and mutex handoff preserves FIFO order across the portable,
accelerated Event and hosted bridge schedulers. A cancellation that arrives
before a grant is skipped; cancellation after a committed grant does not
undo ownership transfer. The granted task can release the permit or lock
through its normal finally cleanup. Tests cover cancelled middle waiters,
post-grant cancellation, zero leaked ownership and actual accelerated
Event execution; real Swoole-family qualification remains release evidence.

Nested groups inherit the earliest absolute monotonic deadline among their
owning scope, current caller and explicitly requested deadline. Grouping
through a longer-lived outer scope cannot extend a caller's deadline.
Already-cancelled callers are rejected before allocating a child source
or scheduling group work; cancellation after admission still cancels and
joins the group through the existing structured ownership path.

A structured scope preserves the original callback or task-group failure
when independent shutdown work also fails. Secondary cleanup failures
remain inspectable on the scope; when there is no primary failure, cleanup
failure is reported directly. Failure-check handle cancellation attempts all
independent handles and retains rejected ones for explicit close retry.
Shutdown callbacks and source disposal are not skipped by an earlier
failure-check retirement error.

Structured scope ownership is directional: active root/background owners keep
the scope alive, while child task notifications share one weak owner reference
per scope. A retained completed task does not keep its closed scope alive.
Attached request completion consumes its observer before notification, releases
its completion consumer, and retires scope accounting even if cleanup throws.
Retained-task and exactly-once completion regressions cover these boundaries.

All reactor adapters share the same checked logical handle allocation and
bounded diagnostic timing arithmetic. Select and Event use the same validated
callback threshold; the Swoole host retains its native scheduling ownership.
No native handles, callback timing semantics or adapter-specific readiness
maps are merged when their actual contracts differ. Handles remain monotonic
across timer, defer and stream registrations and are never recycled.

Composite suspension retirement
-------------------------------

A composite stream wait records each successful registration before the
next native registration is attempted. Settlement revokes the wake consumer
before retiring independent watchers and deadline observers. A native
retirement rejection retains only unresolved handles for scheduler-owned
retry; it cannot re-dispatch a terminal task. New native suspensions and
new tasks fail admission while those handles cannot be retired. Standalone
execution stops its own drive if all tasks settle with unresolved handles;
attached execution never stops the host reactor. The original registration
or cancellation failure remains primary. A permanently rejecting backend
still requires recovery; this is not a guarantee of native deregistration.

Host readiness callbacks carry the exact monotonic logical handle, not only
a resource identifier. A queued callback for a removed handle cannot target
its replacement. Native ext-event deletion failure retains the registration
and its indexes for explicit retry instead of reporting successful cleanup.

Committed scheduler wake recovery
---------------------------------

A new task is not admitted when its initial defer fails. A committed
resumption instead remains in the bounded ready queue and can use one
one-shot timer wake if native defer rejects it. If both wake paths fail,
``CoroutineRuntime::recoverPendingWork()`` explicitly retries scheduling
without dispatching user code inline or driving the host reactor. The
host must recover its native scheduling capability first; no detached
poller or claim of recovery under permanent backend failure is made.
