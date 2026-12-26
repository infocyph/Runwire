Runwire 5.0 migration
=====================

This guide describes the 5.0 candidate. Use the documentation for your
installed version in production. The package still requires PHP 8.4 or
newer on a 64-bit build and ext-filter. Composer installs the PHP runtime
without a build step. See :doc:`host-compatibility-3.0` for the requirements
of individual features.

Candidate release notes
-----------------------

Runwire 5.0 adds shared bounded HTTP body transfer, opt-in HTTP content
coding, per-message WebSocket compression eligibility, an explicit
outbound HTTP/2 WebSocket API and opt-in host-native DNS selection. The
listener and terminal API removals below require application changes
when upgrading from 4.2.

The PHP-only candidate at ``5792e130`` passed the matched sustained H1,
TLS H2 and WebSocket workloads against published Runwire 4.2. Median
validated throughput changed by +0.499%, −0.011% and −0.355%,
respectively. These comparisons apply to the measured workloads and
their runners. The fixed HTTP/1.1 and mixed persistent-worker soaks
also passed. See the
`candidate qualification run <https://github.com/infocyph/Runwire/actions/runs/50628636570>`_.

The archived
`implementation tracker <https://github.com/infocyph/Runwire/blob/fe41c988c07a4606164d3c5ff036c2f65cd88a32/docs/plans/runwire-5.0-roadmap.md>`_
and
`qualification evidence <https://github.com/infocyph/Runwire/blob/fe41c988c07a4606164d3c5ff036c2f65cd88a32/docs/plans/runwire-5.0-evidence-ledger.md>`_
record the approved removals, capability limits and raw benchmark artifacts.
The release certification workflow records the result for the exact
release revision.

Choosing each capability
------------------------

.. list-table::
   :header-rows: 1
   :widths: 23 34 43

   * - Capability
     - Runwire 4.2
     - Runwire 5.0 candidate
   * - HTTP streaming
     - Explicit callback and pull exchanges
     - Continue using either interface. Use bounded body sources and pull exchanges for incremental transfer.
   * - HTTP content coding
     - Explicit gzip upload and response adapters
     - Continue using the gzip adapters or opt in to ``HttpCompressionPolicy`` for negotiated responses and explicit client encoding or decoding.
   * - WebSocket deflate
     - Explicit negotiation and compressed send methods
     - Continue using the existing sends or call ``sendMessage()`` with ``compressionEligible: true`` for an eligible message after negotiation.
   * - HTTP/2 WebSocket
     - Native inbound extended CONNECT and a separate HTTP/1.1 client
     - Use ``Http2MultiplexConnection::openWebSocket()`` explicitly on a verified HTTPS connection that received the peer's extended CONNECT setting.
   * - Asynchronous DNS
     - Inject a resolver into the dialer
     - Keep the injected resolver or opt in to ``AsyncDnsResolver::forLoop()`` at worker setup for native selection with a bounded worker alternative.
   * - Inherited sockets
     - Service-manager descriptors adopted through an explicit manifest
     - Bind TCP, Unix and UDP directly.
   * - Terminal I/O
     - Inherited terminal or explicit native PTY on supported hosts
     - Use the existing terminal through ``Command::interactive()``. For programmable subprocess I/O, use pipes.

Inherited socket activation
---------------------------

Runwire 5.0 removes ``SocketActivation``, ``Runtime::listenActivated()`` and
the ``fromActivation()`` factories on the TCP, Unix and UDP listeners.
Register the existing server definition through ``Runtime::listen($server)``
or bind a standalone listener with its ``bind()`` factory.

Stop the service manager from pre-binding the endpoint before switching
to direct binding. Runwire then owns the listener and uses the configured
Unix path policy for a filesystem Unix socket. Keep explicit ``TlsOptions``
when binding HTTPS. Use :doc:`transport-guide-3.0` for configuration and
:doc:`production-operations-3.0` for startup and shutdown.

.. code-block:: php

   $runtime->listen($server);

Optional protocol and DNS features
----------------------------------

Cross-origin HTTP redirects require an explicit ``ClientDestinationPolicy``
in addition to ``allowCrossOrigin: true``. Configure the policy with the
complete application-approved request and redirect URIs, including their
paths and queries. The HTTP client checks each target before sending.

HTTP responses qualify for coding only when the caller marks the entire
representation eligible and the status, headers and length satisfy the
policy. Server selection follows the client's quality weights and breaks
ties in the order Zstandard, Brotli, gzip. A coding must also be available
on the server. Composer suggests ``ext-zstd`` and ``ext-brotli`` for encoding
with supported streaming APIs. Runwire's decoded HTTP paths accept gzip
and identity. Gzip uses zlib. Use the ordinary response writer and client request to
leave coding disabled. See :doc:`protocols-3.0` for wire and decoded limits.

Keep WebSocket messages containing secrets ineligible for compression.
For outbound extended CONNECT, use the same authority as the verified TLS
dial. A rejected tunnel fails its own stream. Choose the HTTP/1.1 client
explicitly for a deployment that uses H1. See :doc:`outbound-handbook-3.0`
for peer verification and request configuration.

Select DNS once at worker setup, within the actual host coroutine when
using Swoole or OpenSwoole. An injected resolver takes precedence. Pass
``preferNative: false`` to select bounded worker DNS explicitly. The caller
continues to own the loop and executor.

Terminal I/O
------------

Runwire 5.0 removes ``ProcessRunner::startTerminal()``, ``TerminalOptions``
and ``AsyncProcess::resizeTerminal()``. The bundled native extension,
its source and the terminal helper are removed.

For a command launched from an existing CLI terminal, grant inherited
input explicitly.

.. code-block:: php

   $runner = new ProcessRunner(new ProcessPolicy(allowInheritedInput: true));
   $result = $runner->run(Command::executable('/usr/bin/top')->interactive());

This uses the existing terminal's job control and window size. Use
``ProcessRunner::startAsync()`` with pipes for application-driven I/O.
Applications that require their own controlling terminal and resize API
can keep using 4.2 with its corresponding extension and helper.

Deployment and rollback
-----------------------

Validate the exact Composer package on each worker configuration. Exercise
TLS, framing, cancellation and cleanup against the deployment's actual peers.
Check behavior with each optional extension present and absent where the
application supports both.

To roll back, restore the published 4.2 constraint and lock file, redeploy
the resolved 4.2 package and restart workers through the host's normal
lifecycle. Restore application calls to the 4.2 APIs before restarting.
Hosts that return to service-manager socket activation must stop the direct
bind first, restore the socket units and manifest, and then start the
4.2 service. Restore the matching 4.2 extension and helper if rolling
back to dedicated PTY sessions.
