Performance methodology, benchmarking and QA evidence
=====================================================

Separate diagnostic measurements from release certification
-----------------------------------------------------------

Native smoke tests, five-pair H1/H2/WebSocket comparisons and sustained
1800-second resource-soak tests measure distinct performance properties.
Short-lived native supervisor smoke runs, filesystem microbenchmarks,
a reproducible protocol diagnostic matrix and a final frozen
five-pair baseline study answer different questions.

Never promote a diagnostic throughput number to a release claim
without matched workload, equivalent host resources, successful
response accounting and independently verified correctness.

Test pyramid
------------

.. list-table:: QA layer
   :header-rows: 1
   :widths: 29 39 32

   * - Layer
     - What it establishes
     - What it does not
   * - Source and PHPForge QA
     - Compile, unit invariants, static checks and style rules
     - Real network throughput
   * - Portable native probes
     - Real loopback TCP/Unix/UDP without prefork assumptions
     - Native prefork support on every host
   * - Real hosted runtime
     - Host-owned request worker correctness
     - Native supervisor behavior under all signal combinations
   * - Native process lifecycle smoke
     - SIGKILL/reload/scale/drain, short/120s resource bounds
     - Final 1800-second release resource plateau
   * - Independent H2 peer
     - External reference protocol interoperability and adversarial cases
     - Guaranteed availability without required PHP extensions
   * - Diagnostic protocol matrix
     - Relative AUTO/FIXED tuning behavior
     - Frozen 2.1.2-versus-3.0 release claim
   * - U15 matched baseline
     - Five 180-second paired runs with variance/correctness gates
     - Future runtimes and workloads not represented by the run
   * - U17 frozen certification
     - Exact immutable source review and entire release gate set
     - Automatic permission to tag or publish

Frozen baseline protocol
------------------------

The current release-certification workflow compares published Runwire **4.2**
(tag ``4.2`` at commit ``6c010c70601d0c9294f832cbee5905f19a393eea``)
against one **frozen** candidate SHA. It first runs a full A/A control on the
same runner, then A/B only if both directions of the A/A comparison pass.
The maximum sustained successful-throughput regression is 2%. Run the same PHP major/minor,
extensions, CPU/RAM quotas, network topology, TLS policy, request
payload distribution and independent peers. Use controlled warmup and
record environmental metadata with every run.

The ``candidate-performance`` pull-request label schedules the exact
candidate's matched HTTP/1.1, HTTP/2 and WebSocket runs and the 30-minute
HTTP soak. Each protocol runs five alternating 180-second pairs after
the appropriate warmup. The 4.2 A/A comparison must pass in both
directions before the workload proceeds to A/B. The HTTP/2 load generator
uses libcurl and verifies the fixture certificate, negotiated protocol and
response body. The hyper-h2 interoperability workflow still checks the
independent protocol fixtures. The common throughput
regression budget is 2%. The final certification trigger also requires
the cleaned release tree, production-only package smoke tests, and
the PHPForge release guard.

For each matched protocol/workload cell, capture at least:

* attempted, admitted, completed, failed and cancelled requests;
* successful requests/second with clear time-window boundaries;
* p50, p95 and p99 latency with full request completion semantics;
* CPU user/system, peak/process-tree RSS and open file descriptors;
* reactor callback lag, queue depth and connection counts;
* absolute and relative measurement variability;
* peer correctness, TLS/ALPN result and any retried requests;
* git SHA, tooling versions, OS/kernel, payload sizes and tuning flags.

The release methodology requires **five paired 180-second comparisons per mode**
(A/A and then A/B),
both baseline and candidate throughput coefficient-of-variation below
**2.5%**, a 30-second warmup before every trial, and strict p95/p99,
RSS, successful RPS and correctness gates.
Do not average away one failed peer, restart a bad trial silently
or count rejected requests as successes.

Resource soak: 1800 seconds
---------------------------

The final process-tree soak lasts 1800 seconds and checks long-running
CPU/RSS/FD, cache/GC/OPcache effects, repeated worker recycle,
connection teardown and absence of stale processes. A short native
supervisor smoke test **does not** replace a full 1800-second resource
soak. Sample the full process tree rather than only
the parent PHP heap.

A flat parent heap is insufficient when worker children leak native
extension memory or file descriptors. Sample at consistent intervals,
capture per-child peak RSS, count live PIDs before/after, and verify
that each admitted transaction still received a correct response.

Load-generator methodology
--------------------------

Keep the generator separate from the measured server and show spare
CPU/RAM/network headroom; otherwise generator saturation can appear
as a server throughput plateau. Warm caches and TLS sessions
consistently, but also retain cold-path security tests. Alternate
trial ordering to avoid thermal/time-of-day effects. Preserve raw
samples and all failure diagnostics; summaries must be reproducible
from the raw evidence.

For outbound performance, benchmark both sequential and overlapped
DNS/dial/TLS/HTTP operations. Measure a true connection-pool hit
separately from a new connection; ensure the reuse key does not cross
tenant/identity boundaries.

Reproducible repository gates
-----------------------------

.. code-block:: console

   php tests/smoke/native_supervisor_soak.php
   php tests/smoke/native_autoscale_http_traffic.php
   php tests/smoke/native_filesystem_smoke.php

The repository's active workflow definitions are:

* ``.github/workflows/security-standards.yml``
* ``.github/workflows/source-audit.yml``
* ``.github/workflows/documentation.yml``
* ``.github/workflows/portable-native.yml``
* ``.github/workflows/http2-independent-reference.yml``
* ``.github/workflows/real-host-acceptance.yml``
* ``.github/workflows/swoole-coroutine.yml``
* ``.github/workflows/release-candidate.yml``
* ``.github/workflows/release-certification.yml``

Read each script's arguments and prerequisite extensions before
running it. Workflow names are not claims that every required release
comparison has already been executed on the current SHA.

Acceptance and evidence policy
------------------------------

A task is QA-accepted only when its exact acceptance contract,
independent test evidence and required full quality gates pass. For
a reported result, publish links to source SHA and the immutable CI
run, raw artifacts, workload definition, threshold and failure
counts. Keep diagnostic findings, accepted feature tests and
release-certification decisions in separate categories.

See :doc:`performance-security-3.0` for feature-specific methods,
:doc:`observability-handbook-3.0` for telemetry,
and :doc:`migration-playbook-3.0` for rollout risk.
