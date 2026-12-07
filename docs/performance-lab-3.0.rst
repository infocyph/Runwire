Reproducible performance laboratory
===================================

Release gate, not a marketing benchmark
----------------------------------------

Use these ten measurement categories to profile runtime throughput,
latency, concurrency and resource stability. Short diagnostics cannot
replace sustained measurements. Compare against a pinned source revision.

Every accepted result must include a complete environment and load
generator provenance: PHP binary and config, OS/kernel, CPU and quotas,
memory, OPcache/GC, extensions, protocol/ALPN, trust configuration,
worker counts, exact request/response payload, concurrency, samples,
errors, CPU/RSS/FD and p50/p95/p99. Measure **successful responses**,
not connection attempts or client-side writes.

.. list-table:: Performance measurement checklist
   :header-rows: 1
   :widths: 20 45 35

   * - Task
     - Evidence required
     - Insufficient substitute
   * - Handler profiling
     - Real cold/warm handler, context, loop and syscall attribution
     - Single no-op callback timing
   * - Concurrency sweep
     - Warmed concurrency sweep, success RPS, p50/p95/p99, CPU/RSS/FD
     - One peak-RPS sample
   * - Tracing overhead
     - Tracing on/off comparison with same controlled workload
     - Assumption that logging is free
   * - Protocol overhead
     - Separate H1 plaintext/TLS and H2 HPACK hot paths
     - A synthetic result without the measured protocol
   * - Slow peers and resets
     - Mixed slow receiver, reset/cancel and recycle correctness
     - A handshake that merely succeeds
   * - Outbound pooling
     - Sequential/overlapped outbound and valid connection-pool benefit
     - An in-memory mock connector
   * - Independent protocol peers
     - Independent real H1/H2 and supported WebSocket client/server peers
     - Only a client or a fake protocol
   * - File/network fairness
     - Process file I/O + socket + autoscale interleaving and loop fairness
     - Filesystem-only throughput
   * - Matched performance
     - Five paired 180s trials each for A/A and A/B, with CV, p95, p99, RSS and RPS gates
     - Five-second AUTO/FIXED diagnostics
   * - Resource soak
     - Full 1800-second process-tree CPU/RSS/FD/GC/OPcache soak
     - Parent-only memory and 120-second smoke

Attribution and concurrency sweeps
------------------------------------

Use separate cold and warmed phases. Measure handler dispatch,
context creation, readiness loop polling, syscall read/write,
TLS handshake and protocol framing where applicable.
Report both absolute time and percentage of total latency.
Trace-on/off tests must hold logger settings and sink constant.

Sweep concurrency through saturation, not only one favorable point.
Confirm load-generator headroom on a separate measured process/host;
otherwise generator saturation can masquerade as server throughput
or artificially improve p99.

Protocol measurements
---------------------

The repository provides real protocol diagnostic runners:

.. code-block:: console

   bash benchmarks/adaptive_http12_certify.sh 5 benchmark-results/adaptive-http12

The value `5` above is a **five-second phase** for short diagnostics,
not a full matched comparison. Retained protocol qualification uses independent peers.

For simultaneous protocol shutdown/cancellation, inspect and run
`benchmarks/mixed_native_lifecycle.py` in its provisioned native
interop CI environment. It checks independent H1/H2/TCP/UDP peers
and accepted stream bodies, not a fake packet echo.

Outbound and filesystem mixed work
-----------------------------------

Separate cold dial/DNS/TLS, established-pool hits, sequential exchange
and genuine overlapped I/O. Reuse must honor original origin,
tenant, TLS validation, ALPN, proxy route and policy revision.
Credential or identity violations invalidate any apparent speedup.

Process workers execute bounded off-reactor filesystem operations.
Measure executor worker count, pending queue, cancellation and
memory along with socket latency and worker autoscale changes:

.. code-block:: console

   php tests/smoke/native_filesystem_smoke.php
   php tests/smoke/native_autoscale_http_traffic.php
   php tests/smoke/native_supervisor_soak.php

These commands are short diagnostics, not full sustained resource checks.

Paired 180-second calibration and release comparisons
------------------------------------------------------

Repository matched-pair runner
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The repository already provides a guarded end-to-end comparator:
``benchmarks/matched_release_certification.sh``. It expects
**three** arguments: a complete published 4.0.1 source checkout,
a separate frozen candidate checkout and an output directory.
Run A/A first on the same runner. It compares two instances of the
published baseline in both directions. Run A/B after calibration passes.

From the Runwire repository root, substitute the reviewed candidate SHA
for ``<candidate-SHA>`` in the commands below.

.. code-block:: console

   git worktree add --detach /tmp/runwire-baseline refs/tags/4.0.1
   git worktree add --detach /tmp/runwire-candidate <candidate-SHA>
   composer install --working-dir=/tmp/runwire-baseline --no-dev --no-interaction --prefer-dist --no-progress
   composer install --working-dir=/tmp/runwire-candidate --no-dev --no-interaction --prefer-dist --no-progress
   export RUNWIRE_BASELINE_BUILD="$(git -C /tmp/runwire-baseline rev-parse HEAD)"
   export RUNWIRE_CANDIDATE_BUILD="$(git -C /tmp/runwire-candidate rev-parse HEAD)"
   RUNWIRE_COMPARISON_MODE=aa bash /tmp/runwire-candidate/benchmarks/matched_release_certification.sh \
       /tmp/runwire-baseline /tmp/runwire-candidate benchmark-results/matched/aa &&
   RUNWIRE_COMPARISON_MODE=ab bash /tmp/runwire-candidate/benchmarks/matched_release_certification.sh \
       /tmp/runwire-baseline /tmp/runwire-candidate benchmark-results/matched/ab

The shell harness validates OPcache enabled for CLI, Linux CPU affinity
using distinct physical client/server cores, exact runtime hashes, a
30-second warmup before each trial, 5 alternating baseline/candidate pairs
lasting 180 seconds each, full successful-response correctness and
the release regression budget of 2% for median successful throughput.
Each mode emits raw trial JSON, both summaries and ``comparison.json``.
A/A also emits ``reverse-comparison.json``. A failed correctness,
variance or regression gate exits nonzero.

Do **not** substitute diagnostic 5-second scripts, a shared saturated
client/server CPU, a baseline from the wrong package revision or an
incomplete trial. The current runner covers its **specified H1
baseline workload**; additional H1/TLS, H2 and WebSocket real
counterpart profile cells require separate evidence. A successful
H1 matched run does not qualify every protocol.


For each required protocol/workload cell:

#. Freeze both revisions and publish the exact source and QA identities.
#. Use matched PHP, extensions, hardware and server policies.
#. Warm each version immediately before each measured trial.
#. Alternate comparison order to reduce time/thermal drift.
#. Capture **five** complete old/new trials of at least 180 seconds.
#. Verify every protocol response, body length and accepted request.
#. Record individual p99, CPU/RSS/FD, correct RPS and error rates.
#. Require the coefficient of variation for **both** versions below
   **2.5 percent**, without discarding bad trials.
#. Apply the frozen release p95/p99/RSS/RPS regression budgets.
#. Archive the raw logs, script hashes and measurement artifacts.

Certification requires both the same-runner calibration and the
comparison against the actual published 4.0.1 checkout.

Continuous 1800-second process-tree soak
-----------------------------------------

Run a full **1800 seconds** at representative network and file load,
with repeated worker scale, recycle, pending dial cancellation and
protocol peers. Sample the **entire process tree**, including
executor subprocesses, native worker RSS, CPU, FD, GC and OPcache.
A stable parent heap is insufficient when child processes leak.
After termination, check for zero stale worker PIDs and watchers.

Accept only when all mandatory workloads have complete results and
no unbounded resource growth or data loss. When a retained capability is unavailable, mark that cell **not certified**;
do not invent fallback performance.

Reproducibility record
----------------------

.. code-block:: text

   experiment id and UTC time
   baseline SHA / candidate SHA
   server PHP binary and configuration
   loaded extensions
   OS/kernel/CPU/memory/cgroup limits
   generator version, location and spare headroom
   protocol, ALPN, payloads, concurrency and sample duration
   successful RPS, errors, resets, completed body checks
   p50/p95/p99, process-tree CPU/RSS/FD/GC/OPcache
   warmup, trial order, five matched data points and both CV values
   anomaly notes, raw logs, artifact hashes and reviewer disposition

See :doc:`performance-qa-handbook-3.0` and
:doc:`operations-exercises-3.0`. Validate all applicable protocols and sustained resource budgets before
making production performance claims.
