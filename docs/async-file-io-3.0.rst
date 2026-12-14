=============================
Bounded asynchronous file I/O
=============================

This chapter documents bounded filesystem operations executed by worker
processes, their cancellation semantics and unsupported I/O guarantees.

The ``Filesystem\AsyncFileSystem`` facade delegates each bounded
operation to a reusable ``Executor\ProcessExecutor`` running blocking PHP
filesystem calls inside separate worker processes. The event loop only
reads and writes nonblocking IPC pipes, never calling ``file_get_contents``
or ``fwrite`` directly in the reactor thread. Worker count and queue length
are explicitly configured. Each executor also caps the total retained encoded
request packets (queued and active) at 16 MiB; submissions that exceed either
admission limit throw an overflow exception. This is not a total process RSS
limit: transient serialization and worker I/O buffers are separate. Invalid operations, cancellations and deadlines
complete callbacks exactly once.

The facade offers bounded ``read``, offset ``write``, ``stat``,
``rename``, ``unlink``, ``cancel``, and the additive Runwire 4.2
operations ``open``, ``copy`` and ``replace``. A single binary read,
write or replacement payload is limited to 1 MiB. A worker-local copy
is limited to 64 MiB. The facade borrows the supplied executor; callers
close it on scope/worker shutdown. The facade transports paths and binary
contents losslessly using bounded Base64 fields, including non-UTF-8 Unix
filename bytes. Decoded paths still pass through the same worker-side
authorization and file-kind checks. Direct raw JSON executor callers must
supply valid UTF-8 strings or use the explicitly encoded path fields.

.. code-block:: php

   <?php
   use Infocyph\Runwire\Executor\ProcessExecutor;
   use Infocyph\Runwire\Filesystem\AsyncFileSystem;
   use Infocyph\Runwire\Loop\SelectLoop;

   $loop = new SelectLoop();
   $executor = new ProcessExecutor($loop, 2, 32);
   $files = new AsyncFileSystem($executor);

   $files->read('/safe/data.bin', 4096, function (string $bytes, ?Throwable $error): void {
       // Check $error before consuming $bytes.
   });
   $executor->onDrained(static function () use ($executor): void {
       $executor->close();
   });
   $loop->run();

**Important limitations:** This is not kernel async I/O, filesystem
sandboxing, atomic durable replacement, cross-device atomic renaming,
or race-free symlink/TOCTOU protection. Open handles reserve a bounded
worker slot; they do not expose native stream resources.
No native filesystem accelerator is currently qualified or selected: the
portable process-backed executor is the only supported implementation.
Optional native loop extensions accelerate socket/event readiness, not disk
I/O. A future native file backend must separately demonstrate off-reactor
execution, correct cancellation and deadline ownership, and equivalent real
file tests before capability detection may select it. Existing callers never
silently switch to a synchronous file path when an extension is absent.
Untrusted paths need an explicit filesystem access policy. A successful
``fflush`` does not imply durable ``fsync`` across power failure.


Bounded file to network streaming
========================================================

The experimental Coroutine/Filesystem/ScopedFileTransfer reuses one scope-owned
ScopedFiles executor and AsyncConnection. Sending and receiving both operate on
at most 16 KiB at a time, with a 64 MiB cap per call. Outbound transfers suspend
on network write pressure and keep the connection's configured send budget.

The caller retains authority over path access, connection ownership, graceful
shutdown, destination truncation and atomicity. This class does not promise
file-system sandboxing, fsync durability or a working generic HTTP client.

Rename, flush and crash durability boundaries
=============================================

``AsyncFileSystem::write`` performs a worker-local buffered write and an
``fflush`` before closing the file handle. It does **not** call ``fsync`` or
``fdatasync``, and its success means the requested bytes were accepted by
the worker/OS, not that data survived power loss. ``rename`` delegates to
ordinary host ``rename()`` and reports its exact success or failure.

On supporting local filesystems, ``AsyncFileSystem::replace`` is an
opt-in same-directory replacement: it exclusively creates an owner-only
stage, completes the write and buffered flush, optionally calls native
file ``fsync`` (``syncFile: true``), checks stage identity and the
same-device regular-file target, then publishes using host rename
semantics. It refuses symbolic-link targets. The replacement is limited to
1 MiB, and old metadata/permissions are not preserved. There is no
explicit cross-device copy/delete fallback or directory fsync.

This is **not** a crash-durable transaction. A cancelled operation or
forcibly killed worker may leave a private ``.runwire-replace-*``
stage or an unknown publication outcome. Ordinary worker-side failure
attempts cleanup only if the stage still matches the opened descriptor.
Reconcile the target state before retrying; stale stages require
operator-controlled cleanup. The directory must be controlled by the
application/operator, not concurrently writable by a hostile party.

Portable open-file API contract and limitations
-----------------------------------------------

``AsyncFileSystem`` implements ``AsyncFileOperationsInterface`` and
delivers an ``AsyncFileHandleInterface`` in the open completion callback.
The concrete ``AsyncFileHandle`` keeps a regular file open in one exclusive
executor worker. ``FileAccessMode::READ``, ``WRITE`` and
``READ_WRITE`` restrict the permitted operations. The handle supports
offset reads, writes, descriptor stat and explicit close. Its concrete
``flush($completion, durable: true)`` requests native file fsync; the
default flush only drains PHP buffering. Neither operation syncs the
containing directory.

Each handle consumes one configured worker slot until its descriptor
is released. Only one pending operation per handle is allowed; unrelated
jobs wait if all workers are reserved. Closing an idle handle immediately
revokes its unique session identifier and queues bounded descriptor cleanup.
The worker becomes reusable only after acknowledging closure. Closing
with outstanding work, failed cleanup admission or missing acknowledgement
retires the worker instead. A timed-out active job also invalidates its
session. A new handle always receives a new session identifier, even when
it reuses the same healthy worker. Explicit close in an owned lifecycle
is required; destructor cleanup is best-effort. Normal active retirement
reaps asynchronously; explicit executor shutdown and exceptional cleanup
registration failure may wait synchronously. Drained notifications wait
for pending jobs (including descriptor cleanup) and retiring workers, not
live idle handles. A handle cannot be transferred to a replacement worker.

``AsyncFileSystem::copy`` opens both file descriptors in one worker,
compares device/inode identities before writing, and rejects aliases
(including hard links and symlinks resolving to the same file). It copies
a bounded range with native stream copying and returns the actual byte
count, preserving destination bytes outside that range. It does not
collect file contents in reactor memory or promise a stable source
snapshot, atomic copy, truncation or rollback on cancellation.

.. code-block:: console

   vendor/bin/pest tests/AsyncFileApiContractTest.php tests/AsyncFileHandleTest.php
   vendor/bin/pest tests/AsyncFilePathPolicyTest.php tests/AsyncFileSpecialFileSafetyTest.php

Restricted worker-side paths
------------------------------------------------

``AsyncFileSystem($executor, rootDirectory: '/srv/app/data')`` enables an
optional canonical-root boundary for read, write, stat, rename, unlink,
open, copy and replacement.
Each subprocess rejects ``..`` traversal, symlink path components, missing
parents and paths outside the configured absolute Unix directory before
performing filesystem I/O. Restricted checks remain entirely off the reactor.
Without a configured root, the historical host-permission semantics remain.

This is **not** a race-free filesystem sandbox: another process may swap
path components between worker-side validation and ``fopen``/``rename``.
Use operating-system isolation and a separately audited descriptor-relative
openat2 or equivalent backend for adversarial multi-user writable directories.
Worker-side path/permission regression tests cover common adversarial
inputs and document the remaining concurrent-mutation TOCTOU boundary.
That acceptance is **not** a promise of kernel-enforced sandboxing.


Adversarial filesystem path and permission checks
-------------------------------------------------

The security regression suite ``tests/AsyncFileSystemSecurityTest.php``
executes real worker-backed operations against lexical parent traversal,
off-root paths, leaf and ancestor symlinks, symlinked roots, unreadable and
unwritable leaves, and prohibited rename/unlink/stat operations. It verifies
that the original outside file and allowed file remain unchanged, and that
all worker handles/watchers are retired.

The PHPForge security and functional matrix covers these worker tests.
That acceptance verifies checked path and permission cases only.
It does **not** eliminate a time-of-check/time-of-use race if another
process can rename or replace path components between validation and the
subsequent PHP filesystem syscall. Configure filesystem isolation and refuse
untrusted mutable path roots until descriptor-relative access is supported.

Worker resource profiling (diagnostic)
--------------------------------------------

On PHP CLI environments with nonblocking subprocess pipes, the bounded
benchmarks/async_file_worker_profile.php exercise writes, verifies,
reads and deletes isolated files through two process-backed workers.
It records event-loop heartbeat ticks, queue pressure, validated throughput
in bytes per second, peak process RSS and heap. Separate PHP 8.4/8.5
benchmark artifacts are diagnostic only: no published 2.1.2 filesystem
throughput comparison or release certification is implied. This does not
provide durable fsync or a race-free path sandbox.

.. code-block:: console

   php benchmarks/async_file_worker_profile.php 32 16384

One-versus-two worker sensitivity (diagnostic)
----------------------------------------------------

The worker-backed file profile now accepts a third numeric argument, a
bounded worker count of 1–4. The CI benchmark jobs execute identical
32 by 16 KiB byte-verified workloads with one and two PHP worker processes.
Version-specific JSON records throughput, event-loop heartbeats, queue
pressure, utilization, and parent-only RSS. Matched comparison artifacts
record a ratio but impose no invented minimum speedup. These runs do not
certify native asynchronous file I/O or release performance.
