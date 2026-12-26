.. _runwire-index:

===========================
Runwire developer handbook
===========================

This handbook documents the Runwire 5.0 candidate APIs, integration patterns, runtime
requirements and operational limits. Use the migration guide when
upgrading an application from an earlier version. Start with :doc:`upgrade-4.0`
for the breaking changes introduced in 4.0 and :doc:`process-supervision-4.1`
for subprocess controls and inherited terminal I/O. For the 4.2
streaming, compression and extended CONNECT features, see :doc:`protocols-3.0`.
For the 5.0 candidate's capabilities, listener setup and rollback, see
:doc:`upgrade-5.0`. Historical 3.0 migration pages are retained
for reference; existing chapter URLs remain stable.

The handbook is written for application developers, native and
host-owned runtime integrators, operators, performance engineers
and security reviewers. Features requiring optional PHP extensions or host capabilities are
identified in the relevant chapters.

If this is your first visit, read :doc:`start` and
:doc:`handbook-3.0`. For practical examples and configuration options, see
:doc:`tutorials-3.0` and :doc:`configuration-reference-3.0`.

.. toctree::
   :maxdepth: 2
   :caption: Start here

   start
   features
   roadmap
   handbook-3.0
   upgrade-4.0
   upgrade-5.0
   quickstart-lab-3.0
   feature-workflows-3.0
   architecture
   runtime-lifecycle-3.0
   configuration-reference-3.0

.. toctree::
   :maxdepth: 2
   :caption: Networking and asynchronous application development

   inbound-handbook-3.0
   outbound-handbook-3.0
   transport-guide-3.0
   protocols-3.0
   protocol-failure-atlas-3.0
   connection-policies-3.0
   concurrency-handbook-3.0
   coroutine-network-3.0
   filesystem-handbook-3.0
   async-file-io-3.0
   tutorials-3.0

.. toctree::
   :maxdepth: 2
   :caption: Operation, security and verification

   supervision-handbook-3.0
   process-supervision-4.1
   host-compatibility-3.0
   production-operations-3.0
   monitoring
   operations-exercises-3.0
   observability-handbook-3.0
   troubleshooting-handbook-3.0
   security-handbook-3.0
   performance-qa-handbook-3.0
   performance-lab-3.0
   performance-security-3.0

.. toctree::
   :maxdepth: 2
   :caption: Migration and contributing

   migration-playbook-3.0
   compatibility-audit-3.0
   migration-3.0
   documentation-maintenance-3.0

**Key capability exclusions:** Nested TLS for an HTTPS proxy plus HTTPS origin is unsupported,
and the asynchronous filesystem implementation uses bounded
process-worker I/O rather than qualified kernel-native AIO.
Native HTTP/3, QUIC and WebTransport remain outside the supported protocols.
Outbound WebSocket clients select HTTP/1.1 or use an explicit RFC 8441
stream on a verified TLS+h2 connection.

For precise class and method signatures, consult the PHP sources and the
worked examples in each topic guide.
