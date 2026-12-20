Process execution and supervision
=================================

Runwire 4.1 adds optional supervision to the existing synchronous
ProcessRunner. Original command, consumer and policy defaults remain
available. The separate asynchronous ProcessExecutor and worker Supervisor
contracts remain available. Runwire 4.2 adds ``ProcessExecutor::closeAsync()``
to stop admissions, cancel work and reap retired workers on the owning loop.
``onDrained()`` confirms no outstanding jobs or retirement ownership; the
original ``close()`` remains a synchronous fallback when the loop is abandoned.
Both executor retirement paths reap only terminal direct children; explicit
close polls for at most one second per attempt. A failed reactor timer or
unresolved retirement blocks new admissions and retains the worker slot.
Call close() explicitly to retry shutdown; a failed or timed-out reap is not
reported as drained. A worker that the OS cannot terminate remains owned.

.. code-block:: php

   use Infocyph\Runwire\Process\Command;
   use Infocyph\Runwire\Process\ProcessControl;
   use Infocyph\Runwire\Process\ProcessPolicy;
   use Infocyph\Runwire\Process\ProcessRunner;

   $runner = new ProcessRunner(new ProcessPolicy(
       allowedExecutables: [PHP_BINARY],
   ));
   $result = $runner->run(
       Command::executable(PHP_BINARY, ['-r', 'echo "ready";']),
       control: new ProcessControl(
           cancelled: static fn (): bool => false,
           heartbeat: static fn (): bool => true,
           heartbeatIntervalSeconds: 0.5,
           idleTimeoutSeconds: 5.0,
       ),
   );

The optional native cancellation token and probe are checked before launch
and during execution. A heartbeat returns false when a lease is lost;
exceptions from callbacks remain primary. Callbacks and stream consumers
are synchronous and must return promptly: a blocked callback cannot be
preempted by the runner.

Idle time measures observed pipe input progress or output bytes, including
truncated output. Asynchronous readiness waits use the latest observed
activity deadline after each bounded I/O turn, rather than the previous
turn's idle deadline. Heartbeat timing uses a fresh monotonic reading
after cancellation probes; no-control execution avoids that extra reading. It cannot measure fully inherited or discarded descriptors.
Total and idle deadlines use monotonic time. Unlimited total duration requires
explicit allowUnlimitedTimeout policy and unlimitedTimeout control; cleanup
still has finite escalation deadlines.

Cooperative coroutine execution
-------------------------------

``ProcessRunner::runInScope($scope, $command, ...)`` reuses the synchronous
runner's validation, byte ceilings, exit status and termination state machine.
On POSIX, it performs bounded zero-wait pipe turns and yields through the
active coroutine scheduler on current stream readiness, with a bounded
status/deadline timer fallback when no pipe is ready. Each suspension
cancels all sibling watchers and its timer on settlement or rollback.
Existing synchronous ``run()``
retains its readiness wait. Process-wide signal ownership, inherited input
and Windows are rejected before cooperative spawn. Callbacks must still
return promptly. Task cancellation propagates through bounded exceptional retirement using
cleanup-only scheduler futures; a cancelled task retains ownership until
reap or the post-kill deadline without blocking the loop. Independent
loop-owned handles are available through ``startAsync()`` below. Async startup rollback and unresolved termination transfer to the bounded
detached registry and request a coalesced retry on the owning driven loop.

Independent loop-owned execution
--------------------------------

``ProcessRunner::startAsync($loop, $command, ...)`` returns an
``AsyncProcess`` handle immediately after validated launch. The process-local 64-handle ownership ceiling includes in-flight launch
reservations, live handles and unresolved detached children. Drive the
owning loop to completion, use ``onComplete()`` for one pending terminal
observer, and read ``result()`` only after completion. ``await($scope)``
waits cooperatively on the same owning loop with one pending coroutine
waiter; cancelling that waiter does not cancel the independent process.
The owning-loop requirement also applies to already completed handles;
use result() to inspect a terminal handle without coroutine waiting. ``cancel()`` requests
normal bounded escalation and retains the terminal result. ``close()``
explicitly abandons the invocation, force-terminates and detaches outstanding
native ownership without waiting; its result throws rather than claiming
exit. The same POSIX and noninteractive restrictions apply. Callers must
drive the loop, and cancel/drain or close all handles before abandoning it.
Failed asynchronous launch rollback never explicitly waits for native exit;
synchronous launch retains the original bounded wait contract.
Ordinary asynchronous failures retain the native handle and poll termination
without blocking until the configured post-kill deadline, before publishing
the original failure. At that deadline, or if status/scheduling fails,
remaining ownership is transferred to the bounded detached registry.
Explicit abandonment still detaches immediately. Driven async loops share
one best-effort detached-registry retry timer per loop, for up to one second.
If the loop is not driven, registration fails, or that budget expires,
the bounded process registry retains ownership for subsequent launch-time
reaping. This is not a guarantee of termination for uninterruptible children.

Output and input
----------------

CAPTURE_AND_STREAM sends output to a consumer while retaining bounded capture.
The original combined budget is preserved when no separate stream budget is
selected. streamLimitBytes permits a separate finite budget within the policy
maximum. unlimitedStreaming requires an explicit policy grant and does not
make retained capture unlimited. TRUNCATE may continue forwarding output
beyond the capture limit; TERMINATE stops on an exceeded applicable limit.

Command::inheritInput() requires allowInheritedInput policy. interactive()
inherits all three standard descriptors; it does not allocate a PTY.
Inherited input bypasses pipe input accounting. Opt-in handleSignals requires
PCNTL and refuses custom or already-owned parent handlers; prior handlers
and async mode are restored.

When termination begins, the runner closes piped stdin and discards any
pending input. Stdout and stderr can still drain during shutdown.

Portable resource accounting
----------------------------

``ProcessRunner::ownershipSnapshot()`` reports the process-local native
runner active/reserved/detached counts and limit. ``AsyncProcess::sampleResources()``
returns existing live monotonic elapsed time, bytes acquired from stdin,
observed stdout/stderr bytes, retained capture bytes and open pipe count.
It returns null after completion; terminal ``ProcessResult`` retains its
existing duration and observed output statistics. Input acquisition is
not proof of child consumption; inherited descriptors are not observed.
``ProcessExecutor::resourceSnapshot()`` exposes separate active/retiring
worker occupancy, job capacity, retained encoded request packet bytes,
and the sum of live response buffers with their configured aggregate
ceiling (worker limit times per-worker packet limit).
These are on-demand observations, not extra per-chunk instrumentation.
Portable PHP cannot attribute process-specific CPU/RSS/PSS reliably across
concurrent child invocations; do not infer these from parent allocator
memory or aggregate getrusage counters. Linux supervisor tree sampling is
a separate optional capability, with its documented visibility bounds.

Security boundaries
-------------------

Use an explicit executable allowlist and bounded argument, input, output,
working-directory and environment policies. Absolute executable paths are
the default; basename lookup is only allowed through configured trusted
canonical directories. Arguments are passed as argv, not shell strings.
No ambient PATH or current-directory lookup is performed. Environment
inheritance is opt-in and reads policy-selected keys from the local process
environment. Validated explicit overlays take precedence.
Executable search and explicit cwd grants are checked against canonical
paths, including symlink targets. Windows admits only canonical executable
paths ending in .exe, not command scripts, device namespaces or alternate
streams. An omitted cwd inherits the caller's current directory; the root
allowlist restricts explicit overrides, not the child's subsequent access.
The policy is not a sandbox: use operator-controlled executable and cwd
roots, trusted argv semantics and explicit environment grants. Concurrent
hostile filesystem replacement between validation and launch is outside
this portable contract. Rejection diagnostics do not echo caller-supplied
paths or environment names or values.

Result and migration
--------------------

Normal exit, timeout, idle timeout, cancellation, heartbeat loss, interruption
and output-limit termination have distinct reasons. The first termination
cause is retained during escalation. timedOut() includes idle timeout;
terminationSignal records an observed child signal and interruptionSignal
records parent interruption separately. Unavailable exit status is null. POSIX signal termination has no normal
exit code; a numeric exit such as 143 is not inferred to be SIGTERM.
The owning handle records the first terminal status even during its
termination checks.
Startup and I/O failures throw process exceptions; unexpected caller
exceptions propagate after cleanup. Early child closure of its stdin is not
itself a process failure.

Existing exhaustive matches on termination reasons and I/O modes must account
for new enum cases. Existing positional arguments remain valid; new optional
parameters are appended. Consumers should not infer successful execution from
a zero exit status alone.

Platform limits
---------------

POSIX process groups are best-effort, and Linux additionally tracks
identity-checked known descendants during termination. New descendants
are admitted only after the root is re-observed as running and the
parent start identity matches before and after its child enumeration. Unknown or escaped
descendants, reparenting before discovery, and PID identity races cannot be
universally controlled by portable PHP. Do not treat this as sandboxing.
Interactive input preserves terminal ownership rather than isolating a group.
Native pseudo-terminal (optional Linux CLI)
-------------------------------------------

Use ``Command::interactive()`` with inherited input permission to run in
the caller's existing terminal. Creating a separate controlling terminal
with resize requires the optional native PTY. From a Git source checkout
matching the Composer package revision, build the extension and its trusted
session executable::

    cd native/runwire_native
    phpize
    ./configure --enable-runwire-native
    make
    cc -O2 -Wall -Wextra -Werror runwire_pty.c -o runwire-pty

Load the resulting extension explicitly in non-thread-safe Linux CLI PHP
and supply the absolute path to the built executable. The platform must
provide /dev/ptmx, TIOCGPTPEER and close_range (Linux 5.9+), and PHP POSIX
process signalling. Install both artifacts in operator-controlled paths;
never choose the helper from client input. Check
``TerminalOptions::supported()`` before offering terminal sessions. Actual
descriptor allocation and controlling-session creation are verified during
launch; an unavailable runtime fails closed, without a pipe fallback.

.. code-block:: php

    $loop = new SelectLoop();
    $runner = new ProcessRunner();
    $options = new TerminalOptions('/opt/runwire/bin/runwire-pty', 24, 80);
    $command = Command::executable('/usr/bin/top')
        ->output(IoMode::STREAM, IoMode::NULL)
        ->stdin($input);
    $process = $runner->startTerminal($loop, $command, $options, $onOutput);
    $process->resizeTerminal(40, 100);
    $process->onComplete(static fn () => $loop->stop());
    $loop->run();
    $result = $process->result();
    $process->close();

The command still passes the normal command policy. Standard output and
standard error share one terminal stream, with the configured capture and
streaming limits; the result's stderr is empty. Input is line-disciplined
by the terminal, including control characters such as interrupt. Terminal
startup and shutdown retain the same process owner. Closing
the input source does not simulate terminal EOF: send the configured EOF
character or cancel explicitly. The async handle supports resize, timeout,
cancellation and the existing bounded process retirement. Terminal job
control is provided by the native controlling session. Descendant identity
tracking and termination are best effort, not a sandbox for hostile
processes. Ordinary pipe and inherited I/O modes remain unchanged.

Windows PHP 8.4 supports only inherited or null standard descriptors.
PHP 8.5 and newer provide read-only pipe readiness polling; Runwire uses
that capability for stdout/stderr capture and streaming. Writable subprocess stdin pipes are rejected on all Windows
versions; use inherited stdin or the null device. Windows descendant-tree
ownership is not implemented: termination targets the direct child only.
See the `PHP 8.5 Windows migration notes <https://www.php.net/manual/en/migration85.windows-support.php>`_
for the upstream read-only restriction. Full writable pipe and tree parity
would require a separately qualified native mechanism; Windows Job Objects
are not provided by PHP proc_open. No shell or taskkill fallback is used.
Windows PHP subprocesses may require SystemRoot to initialize extensions
such as cURL. Grant only that environment key in ProcessPolicy and use
Command::inheritEnvironment() explicitly; the runner never inherits the
whole ambient environment automatically. Signed Windows exit codes other
than the native unavailable-status sentinel -1 are preserved as failures.

Background coroutine shutdown
-----------------------------

A rejected shutdown grace timer stops the owning loop rather than leaving
background work with an unbounded drain. Closing the scope attempts timer
cancellation, cancellation propagation and scope cleanup independently;
failed grace-timer cancellation retains the handle for explicit close retry.
The original cleanup failure remains observable. This is not a guarantee
that an uncooperative coroutine can be preempted.

Supervisor shutdown retains its first failure, attempts independent admission
revocation and child stop requests, and falls back to bounded forced reaping
if the reactor refuses the shutdown timer. Restart cancellation attempts all
owned handles and retains rejected cancellations for retry; stale restart
callbacks cannot supersede newer timers. A failed shutdown is not reported
as successful, even if child cleanup succeeds.

IPC pipe watcher cancellation failure does not interrupt descriptor close,
native process retirement or job settlement. Rejected loop handles remain
owned until explicit close retries them; admissions and drain publication
remain blocked while retirement handles are unresolved. A retired worker's
callback cannot acquire a new generation. The first close failure remains
observable even if subsequent cleanup succeeds.

Worker shutdown isolates user completion-observer exceptions after successful
executor retirement, but retains any executor with unresolved native or loop
ownership. A failed retirement is observable and explicit worker close retries
it rather than dropping the executor reference.

Fatal worker exit keeps its classified warmup or runtime exit code even when
failure notification, resource cleanup or the diagnostic sink also fails.
Secondary failures are best-effort class/basename/line diagnostics only;
exception messages and stack arguments are never printed by this path.
