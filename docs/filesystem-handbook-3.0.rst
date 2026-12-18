Asynchronous filesystem operations and streaming
================================================

The exact asynchronous guarantee
--------------------------------

Ordinary PHP filesystem calls are blocking. Runwire's supported
3.0 file backend uses a bounded `ProcessExecutor` with separate
CLI worker processes. The reactor interacts with nonblocking process
pipes and receives completion callbacks; it does not issue filesystem
reads or writes synchronously in a network callback.

No PHP native kernel-accelerated filesystem backend is currently
qualified or advertised by Runwire 4.0. It would be incorrect to label
the process executor as io_uring or native asynchronous disk I/O.
Execution remains subject to host process-spawn and filesystem limits.

Objects and ownership
---------------------

`AsyncFileSystem` is a facade over a caller-supplied executor.
`AsyncFileOperationsInterface` and `AsyncFileHandleInterface` define
operation contracts, implemented by the worker-backed facade and handle.
Each open handle reserves one worker until close, permits one outstanding
operation and is invalidated if its worker generation retires.
`ProcessExecutor` controls worker count, pending
jobs, cancellation, drained notifications and lifecycle diagnostics.
`ScopedFiles` integrates file jobs with coroutine/task ownership.

.. code-block:: php

   <?php
   use Infocyph\Runwire\Executor\ProcessExecutor;
   use Infocyph\Runwire\Filesystem\AsyncFileSystem;
   use Infocyph\Runwire\Loop\SelectLoop;

   $loop = new SelectLoop();
   $executor = new ProcessExecutor($loop, 2, 32);
   $files = new AsyncFileSystem($executor);

   $files->read(
       '/safe/data.bin',
       4096,
       static function (string $bytes, ?Throwable $error): void {
           if ($error !== null) {
               // Report the actual filesystem failure to the owner.
               return;
           }
           // Consume a bounded binary result here.
       },
   );
   $executor->onDrained(static function () use ($executor): void {
       $executor->close();
   });
   $loop->run();

Do not copy this into a service expecting it to halt automatically:
the application should define operation completion, callback error
handling and worker shutdown boundaries. The executor is borrowed by
the file facade, not owned by a single file read.

Available operations
--------------------

.. list-table:: Operation and safety review
   :header-rows: 1
   :widths: 22 45 33

   * - Call
     - Purpose
     - Cautions
   * - `open`
     - Persistent worker-local file descriptor
     - One worker slot per handle; close explicitly
   * - `copy`
     - Bounded descriptor-to-descriptor range copy
     - Rejects aliases; no truncation or cancellation rollback
   * - `replace`
     - Opt-in same-directory publication
     - Owner-only stage; no directory durability guarantee
   * - `read`
     - Bounded binary read
     - Length, EOF, cancellation and max result size
   * - `write`
     - Offset-based binary write
     - Partial results, truncation assumptions, restart safety
   * - `stat`
     - File metadata retrieval
     - Snapshot can race with later open/delete
   * - `rename`
     - Rename path
     - Cross-device and durability caveats
   * - `unlink`
     - Remove named filesystem entry
     - Do not infer authorization from path string
   * - `cancel`
     - Cancel pending or queued work
     - Already dispatched worker operation may have side effects

All path and persistent data reads/writes and copy endpoints use the same
regular-descriptor open and post-open file-kind check. Restricted-root
data operations additionally compare the descriptor device/inode with
the current regular leaf entry before data I/O. A path operation closes
its descriptor after each job. This is not atomic directory confinement:
hostile concurrent path mutation before the native open and hard links
to otherwise authorized files are outside the restricted-root guarantee.

A single binary read/write is limited to 1 MiB in the current facade.
The executor retains at most 16 MiB of encoded request packets and at
most 1,600,000 response-buffer bytes per configured worker between I/O
turns (plus the bounded read chunk during a turn). Observe these distinct
budgets through ``ProcessExecutor::resourceSnapshot()``. They are not an
aggregate process RSS ceiling.
Larger transfers must be chunked, not submitted as giant IPC messages.
Do not keep all chunks in memory before forwarding them; respect
downstream connection pressure and the actual file transfer quota.

Streaming and coroutine scopes
------------------------------

`ScopedFileTransfer` offers bounded chunked transfer behavior under
a coroutine scope, and `ScopedFiles` ties file operations to that scope.
The network transfer facade uses 16 KiB chunks and a 64 MiB total
transfer ceiling. Runwire 4.2 also provides two additive scoped APIs:

- ``readChunks($path, $maxBytes, $consume, $offset, $chunkBytes, $deadline)``
  awaits one read at a time and calls the consumer with binary bytes and
  their absolute offset. It returns the actual bytes consumed, stopping
  at EOF or the ceiling. The consumer may suspend; no next chunk is
  prefetched while it runs.
- ``writeChunks($path, $chunks, $maxBytes, $offset, $deadline)`` awaits
  each nonempty binary chunk from an iterable. It rejects a chunk larger
  than the remaining byte budget or 1 MiB; previous writes are not rolled
  back. It returns the actual bytes written, without truncating the file.

Both use a 64 MiB maximum range; reads default to 16 KiB chunks and allow
up to 1 MiB per chunk. Zero-byte reads and empty zero-byte writes are
no-ops. The same absolute deadline is used for every file job; producer
and consumer application code remains cooperative and must not block the
reactor. The facade does not close its borrowed executor. All awaited file jobs
require an active scheduler task and check both scope and current-task
cancellation before admission; reactor callbacks cannot dispatch through
a scoped facade.

For direct file-to-file transfer, prefer ``ScopedFiles::copy`` in a
coroutine or ``AsyncFileSystem::copy`` with a completion callback,
which opens both regular-file descriptors in one worker, checks device
and inode identity before writing, and uses bounded native stream copying
(up to 64 MiB). It refuses same-file aliases and preserves destination
bytes outside the copied range. Path-based scoped chunks still reopen
their path each time; do not treat them as a stable snapshot. Use an
explicit persistent handle when stable descriptor identity is required.
``ScopedFiles::open()`` creates a ``ScopedFileHandle`` owned by the current
scope, exposing bounded read/write/stat/flush on the same descriptor.
Explicit close is idempotent and revokes the session immediately; scope
shutdown also revokes it. The caller still owns the borrowed executor.
``ScopedFileTransfer::sendFromHandle()`` and ``receiveToHandle()`` reuse
that stable descriptor with the same bounded socket transfer and
backpressure logic as the path-based operations; neither closes the
handle or the connection. Closed, access-incompatible, busy or already-retired sessions are
rejected before consuming network input or waiting on output pressure.
A later worker failure can still interrupt a transfer after bytes have
been consumed; this is not a transactional network-to-file operation.
Callback-based handles remain the caller's explicit responsibility.
``ScopedFiles::replace`` awaits the same one-operation staged replacement,
with optional file sync and the scope's cancellation/deadline. Both scoped
operations reject expired deadlines before job admission. Cancellation
cannot roll back a dispatched copy or prove whether publication occurred.

A practical pipeline is:

.. code-block:: text

   inbound request -> validated bounded file path
       -> coroutine scope -> bounded process executor queue
           -> async read/write completion
               -> response writer with backpressure
                   -> drain and release executor/job state

The application must not read the next unbounded chunk while the peer
is no longer consuming the previous chunk. On client cancellation,
cancel the task and terminate any pending file jobs without leaving
stale reactor pipe watchers.

Filesystem threat boundaries
----------------------------

The async facade is **not** a sandbox or filesystem authorization
service. Before opening a user-supplied path, the application must
enforce its own allowed directory/tenant policy and defend against
symlink, traversal and time-of-check/time-of-use races. The backend
supports opt-in same-directory replacement and native file fsync on
supporting hosts, but does not guarantee crash-durable replacement,
directory fsync, cross-filesystem rename atomicity or a fully portable
locking contract. Forced worker termination may leave a private stage or
an unknown replacement outcome; reconcile before retrying.

For an operator-controlled restricted root, ``replaceRecoverable()`` accepts
an application-retained single-use key (``bin2hex(random_bytes(32))``).
Persist the key and exact target path before submission. Both operations
are also exposed by ``ScopedFiles`` and inherit its cancellation and
absolute deadline contract. The worker creates
an exclusive owner-only journal, holds its exclusive lock, and fsyncs an
HMAC-SHA3-256 receipt binding the target path to the stage device/inode
before writing stage data. After the originating operation has settled and
worker retirement is confirmed (or the originating process is independently
confirmed stopped), ``recoverReplacement()`` can remove only a verified
stage and its journal. A valid receipt with an absent stage permits
journal-only cleanup and returns false. A busy journal or invalid proof
returns an error; both names absent returns false. A stage without a
journal is an explicit unverified-orphan error. Neither result is a
publication verdict.
The destination is never modified by recovery. Do not retry publication
blindly or reuse a key. A kill between stage creation and durable receipt
can still leave an unverified orphan; directory fsync, hostile concurrent
path mutation and power-loss durability are not supported.

A successful callback means the worker reported success for the
particular operation; it does not prove that another process cannot
modify that file immediately afterward.

Process availability and failure
--------------------------------

Some shared hosts disable process creation, process pipes or fork.
The bounded executor must report an unsupported capability instead
of falling back to blocking reactor-thread I/O. Queue saturation,
worker crash, callback exception, cancellation and stop/shutdown
require distinct observations. Keep a finite pending job ceiling.

Use the same trust discipline as for outbound networking: a callback
must complete once even when a cancellation race occurs; an inherited
active executor may not be operated from the wrong PID.

Benchmarking file I/O correctly
-------------------------------

Measure reactor p99 heartbeat latency and file completion latency
separately. Include worker count, queue depth, binary sizes, CPU/RSS,
IPC bytes, error counts and cancellation outcomes. Different
filesystems, page cache states and disk backends affect results.
A cached zero-byte file test is not evidence of sustained throughput.

.. code-block:: console

   php tests/smoke/native_filesystem_smoke.php
   vendor/bin/pest tests/AsyncFileBackendContractTest.php

The file tests demonstrate portable off-reactor completion. Measure
mixed network and filesystem load separately when assessing throughput,
backpressure and sustained resource use.

Related reading: :doc:`async-file-io-3.0`,
:doc:`concurrency-handbook-3.0` and
:doc:`performance-qa-handbook-3.0`.


What happens on a failed or cancelled write
-------------------------------------------

The queue accepts work before a worker finishes it. Cancellation
removes pending ownership but cannot assume that a write already
running in a child had no side effects. Therefore never blindly
resubmit a non-idempotent ``write``/``rename`` after an uncertain
completion; determine the file's actual state first.

For **reads**, use bounded offsets and handle EOF distinctly from a
cancellation error. For **writes**, decide whether a partial result is
acceptable and verify the final byte count. For **renames**, account
for cross-device failure and the absence of a durability guarantee.

.. code-block:: console

   vendor/bin/pest tests/AsyncFileSystemTest.php
   vendor/bin/pest tests/AsyncFileSystemSecurityTest.php
   vendor/bin/pest tests/AsyncFilesystemSocketFairnessTest.php

**When to choose synchronous I/O instead:** a one-off CLI tool without
a busy reactor may be faster and simpler with blocking PHP disk calls.
A long-running reactor with concurrent network peers should isolate
potentially blocking filesystem calls behind a bounded executor.
In both cases, untrusted pathname authorization belongs to the
application and operating-system sandbox, not to a string comparison.
