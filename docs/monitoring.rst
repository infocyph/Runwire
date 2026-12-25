===========================
Monitoring a native runtime
===========================

Enable the supervisor control socket to inspect worker health from the
same host. Use lifecycle logs to see which worker exited, why it exited
and when its replacement became ready. Both features are opt-in.

Configure the control socket
----------------------------

Create a runtime directory owned by the service user and configure a
distinct socket path for each supervisor. Add this before calling
``$supervisor->run()`` on your configured native supervisor.

.. code-block:: php

   use Infocyph\Runwire\Control\ControlOptions;

   $supervisor->control(new ControlOptions('/run/runwire/control.sock'));

The socket defaults to mode ``0600``. Access to it also grants access to
the supervisor's control protocol, so keep it restricted to trusted
operators. The Composer command sends only the read-only status action.

Check a running service
-----------------------

Run the command from the consuming application's Composer project.

.. code-block:: bash

   vendor/bin/runwire status --socket /run/runwire/control.sock
   vendor/bin/runwire status --socket /run/runwire/control.sock --json
   vendor/bin/runwire status --socket /run/runwire/control.sock --json --watch=30

The text view shows runtime identity, generation, worker counts, pending
restarts and each worker's state. JSON exposes the complete control
snapshot, including health flags, restart and exit reason counters, and
metrics. Each sample occupies one output line in JSON mode.

``--watch`` takes ten samples by default and accepts a sample count
between 1 and 3600 with ``--watch=N``. Each sample uses a fresh connection
with a two-second deadline. The command waits one second between samples
and stops immediately if a sample cannot be read.

.. list-table::
   :header-rows: 1
   :widths: 15 85

   * - Exit code
     - Meaning
   * - 0
     - The final snapshot is live, ready and healthy, with no drain in progress.
   * - 1
     - The final snapshot is reachable and at least one health condition is unmet.
   * - 2
     - The socket or reply is unavailable, or the command arguments are invalid.

Send lifecycle records to a collector
-------------------------------------

Configure a writable nonblocking pipe or supported socket stream before
starting the supervisor. The application owns the stream and keeps it
open until ``run()`` returns. For example, a service launcher can supply
descriptor 3 as a pipe to an already-running collector.

.. code-block:: php

   $logStream = fopen('php://fd/3', 'wb');
   if ($logStream === false || !stream_set_blocking($logStream, false)) {
       throw new RuntimeException('Could not open the lifecycle log pipe.');
   }
   $supervisor->logTo($logStream);

   try {
       $supervisor->run();
   } finally {
       fclose($logStream);
   }

Each line is a versioned JSON event. Correlate ``runtime_id`` with the
status snapshot and use ``group``, ``slot``, ``pid`` and ``generation``
to follow worker replacements. Applicable records include classified exit
and shutdown reasons, restart delay and expected-stop status. The
``at_monotonic`` value orders records within a runtime. Add a wall-clock
timestamp at collection time when you need to compare multiple instances.
Lifecycle records omit request IDs and exception payloads.

The supervisor can queue 256 records and attempts up to 16 writes per
50 ms drain. When the queue fills it drops incoming records. Shutdown
makes one final bounded drain and counts any records it could not deliver.
Write failure retires the sink and counts its undelivered records.
Watch ``lifecycle_log_dropped_events`` in the status snapshot for data loss.
PHP callers can also read ``$supervisor->lifecycleLogDroppedEvents()``,
which returns ``null`` when logging is disabled. The collector handles
storage, retention and alerting.

These controls apply to the Runwire native supervisor. For a
host-owned runtime, use the host's worker monitoring and lifecycle logs.
See :doc:`observability-handbook-3.0` for in-process metrics and
:doc:`supervision-handbook-3.0` for worker readiness and restart policies.
