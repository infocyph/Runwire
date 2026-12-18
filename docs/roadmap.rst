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

Potential direction for the next major release
----------------------------------------------

A future 5.0 release may consolidate overlapping interfaces and promote
qualified optional facilities to first-class or default behavior where doing
so would otherwise introduce incompatible changes. An additive or
backward-compatible improvement can still ship in 4.x.

.. list-table:: Capabilities under consideration
   :header-rows: 1
   :widths: 23 36 41

   * - Capability
     - Runwire 4.2 baseline
     - Proposed direction
   * - Shared HTTP streaming and backpressure
     - Explicit pull response exchange over existing H1 and H2 clients, alongside callback streaming
     - A consistent primary streaming contract for inbound and outbound use, with bounded queues, flow credit and deterministic cancellation
   * - Streaming HTTP compression
     - Explicit outbound gzip adapters with optional zlib; representation decoding and negotiation are not automatic
     - Policy-driven coding negotiation and streaming compression where safe, with explicit limits and an opt-out
   * - WebSocket compression
     - Opt-in per-message deflate and explicit compressed sends, with no context takeover
     - First-class negotiated compression governed by message and security policy; uncompressed peers remain supported
   * - HTTP/2 extended CONNECT
     - Opt-in native inbound WebSocket serving; outbound WebSocket connects using H1
     - First-class HTTP/2 WebSocket transport and evaluation of outbound RFC 8441 support; retain independent stream ownership
   * - Native asynchronous DNS
     - Explicit Swoole/OpenSwoole native coroutine resolver; portable default uses bounded workers
     - Prefer a verified native asynchronous resolver when appropriate, with a safe nonblocking alternative on other supported hosts
   * - Inherited socket activation
     - Explicit Linux capability with an optional native extension and validated descriptor adoption
     - First-class service-manager integration while retaining explicit ownership and portable listener creation
   * - Native pseudo-terminal (PTY)
     - Explicit Linux capability with optional native extension and trusted session executable
     - First-class terminal session management where the host supports it, with explicit resize, cancellation and ownership semantics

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
