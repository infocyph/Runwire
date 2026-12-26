Runwire roadmap
===============

This page communicates the intended direction of Runwire to application developers,
framework integrators and operators. It is a public roadmap, not a release schedule
or a promise that every proposal will ship. The documentation of the installed
version remains authoritative for available capabilities, prerequisites and limits.

The 4.x release line
--------------------

Runwire 4.2 adds new capabilities without turning optional facilities into
mandatory dependencies or changing existing public contracts. Subsequent
4.x releases are intended to improve production feedback, bounded resource
usage, security, reliability, interoperability and performance while retaining
compatible defaults. New opt-in facilities can mature within this release line
without waiting for a major release.

For current capabilities and operational constraints, consult :doc:`features`,
:doc:`protocols-3.0`, :doc:`outbound-handbook-3.0`,
:doc:`transport-guide-3.0` and :doc:`process-supervision-4.1`.

Runwire 5.0 candidate
---------------------

The candidate provides the following capabilities through explicit selection.
See :doc:`upgrade-5.0` for the listener API removal, deployment prerequisites
and rollback. Release qualification is in progress.

.. list-table:: Candidate behavior
   :header-rows: 1
   :widths: 23 36 41

   * - Capability
     - Runwire 4.2 baseline
     - Runwire 5.0 candidate
   * - Shared HTTP streaming and backpressure
     - Explicit pull response exchange over existing H1 and H2 clients, alongside callback streaming
     - Bounded request sources, pull responses and shared backpressure with the existing callback and pull APIs
   * - Streaming HTTP compression
     - Explicit outbound gzip adapters with optional zlib; representation decoding and negotiation are not automatic
     - Explicit policy for gzip, Brotli and Zstandard within representation and host codec limits
   * - WebSocket compression
     - Opt-in per-message deflate and explicit compressed sends, with no context takeover
     - Explicit message eligibility after deflate negotiation, with uncompressed sends for ordinary peers and messages
   * - HTTP/2 extended CONNECT
     - Opt-in native inbound WebSocket serving; outbound WebSocket connects using H1
     - Explicit outbound RFC 8441 on a verified same-origin H2 connection with peer support and independent stream ownership
   * - Native asynchronous DNS
     - Explicit Swoole/OpenSwoole native coroutine resolver; portable default uses bounded workers
     - Opt-in loop-scoped selection prefers verified native coroutine DNS and otherwise uses bounded worker DNS
   * - Native supervisor monitoring
     - Programmatic supervisor status and lifecycle events over PHP APIs, with an optional local control socket
     - Composer status command with text and JSON snapshots, bounded watch and opt-in structured lifecycle logs. See :doc:`monitoring`.
   * - Inherited socket activation
     - Explicit Linux capability with an optional native extension and validated descriptor adoption
     - Removed for 5.0. Register listeners directly with the runtime.
   * - Native pseudo-terminal (PTY)
     - Explicit Linux capability with optional native extension and trusted session executable
     - Dedicated PTY allocation and resize are removed. Use the existing CLI terminal via inherited I/O.

Design and adoption principles
------------------------------

* Preserve performance, predictable memory usage and bounded work during slow
  peers, cancellation, failures and high concurrency. Promote a capability only
  after comparable benchmarks, resource and fault-isolation testing, and
  relevant independent protocol or platform verification.
* Preserve security boundaries. Compression must not combine secrets with
  attacker-controlled input, impose unbounded expansion or silently change
  representation semantics. TLS and protocol negotiation must fail securely.
* Keep platform capability detection explicit. A native backend must not
  become a universal installation requirement simply because it becomes the
  preferred backend on a supported host. Missing capabilities retain
  appropriate portable alternatives or fail closed where no safe equivalent
  exists.
* Default selection must not silently widen network access, transfer
  descriptor ownership, create a terminal session or weaken cancellation
  and cleanup ownership.
* Keep dependencies and abstractions proportionate to their measurable benefit.
  Native HTTP/3, QUIC and WebTransport remain outside current scope; this roadmap
  does not commit to restoring them.

Migration expectations
----------------------

* Applications should continue to use the documented configuration and public
  APIs for their installed 4.x version. Do not rely on undocumented defaults,
  internal classes or presumed host capability.
* Announce proposed incompatible defaults, API changes and removals before
  a major release. Document replacement APIs, configuration changes,
  platform requirements and operational or security consequences.
* Where practical, provide explicit selection of new behavior in a compatible
  release before changing the default in a major release. Consumers can
  qualify their workloads and deployment environments independently.
* Use migration notes, release notes and verified examples to describe final
  changes. The major version number and scope are determined by the actual
  compatibility impact, not merely by a feature becoming production-ready.

No release date or specific 5.0 feature set is committed by this page.
