Transport and DNS guide
=======================

Features below have different host and optional extension
requirements. Successful unit tests do not certify a release.

Real inbound TCP, Unix and UDP
------------------------------

The portable native acceptance fixture creates a real HTTP/1.1 listener,
framed TCP listener, Unix stream listener and UDP datagram listener. It
sends actual peer traffic, checks replies and cleans up sockets.

.. code-block:: console

   composer dump-autoload --no-dev --classmap-authoritative
   php tests/fixtures/portable_native_acceptance.php

See tests/fixtures/portable_native_acceptance.php for executable
StreamServer::tcp(), StreamServer::unix(), DatagramServer::udp(), listener
and handler examples. TCP/Unix use a FrameCodecInterface. Unix socket
paths must be absolute with correct permissions; UDP is message-based and
has no stream backpressure or delivery guarantee. Each datagram must
respect admission, message-size and peer policies.

Portable Select can work without PCNTL. Native prefork workers instead
require usable PCNTL/POSIX; host-owned workers belong to their host.
Invalid endpoints or capacity exhaustion must fail explicitly.

Outgoing TCP and Unix
---------------------

Network/DialEndpoint accepts tcp://host:port and unix:///absolute/path.
Network/Dialer verifies a numeric TCP or Unix connection using nonblocking
readiness without performing synchronous hostname resolution. The numeric
dialer currently requires optional ext-sockets for connect verification.

.. code-block:: php

   use Infocyph\Runwire\Loop\SelectLoop;
   use Infocyph\Runwire\Network\Dialer;

   // Start an independent TCP listener on 127.0.0.1:8080 first.
   $loop = new SelectLoop();
   $dialer = new Dialer($loop);
   $dialer->connect('tcp://127.0.0.1:8080',
       static function ($connection, ?Throwable $error) use ($loop): void {
           if ($error !== null) {
               // Propagate failure to the request owner.
               $loop->stop();
               return;
           }
           $connection->closeGracefully();
           $loop->stop();
       });
   $loop->run();
   $dialer->close();

For actual end-to-end sockets, cancellation and resource cleanup run:

.. code-block:: console

   vendor/bin/pest tests/DialerTest.php tests/HappyEyeballsDialerTest.php

Verified outbound TLS
---------------------

TlsClientOptions carries the original peer hostname, trusted CA roots,
optional client certificate/private key and ALPN policy through
DialOptions. A successful handshake requires OpenSSL, chain and peer-name
verification and the required ALPN negotiation. TLS over Unix sockets
is not currently supported; no TLS failure may silently downgrade to
plaintext.

.. code-block:: console

   php tests/fixtures/portable_optional_protocol_acceptance.php
   php -d disable_functions=stream_socket_enable_crypto tests/fixtures/portable_optional_protocol_acceptance.php unavailable
   php -d disable_functions=stream_socket_enable_crypto tests/fixtures/no_openssl_outbound.php

The negative test cases reject unavailable TLS while retaining ordinary
TCP. They do not certify outgoing HTTP/2 client behavior.

Outbound numeric TCP and Unix dials create a fresh PHP stream context for
each connection. They do not inherit a process-global default SSL
``local_cert``, ``cafile`` or peer-policy value from a previous request.
An isolated subprocess regression deliberately poisons default SSL context
with a missing certificate and confirms that explicitly trusted TLS remains
independent while preserving strict peer verification.

.. code-block:: console

   vendor/bin/pest tests/DialerContextIsolationTest.php

Off-loop DNS and IPv4/IPv6 Happy Eyeballs
------------------------------------------

AsyncDnsResolver delegates A/AAAA lookup to bounded ProcessExecutor PHP
subprocesses so the reactor never falls back to blocking name resolution.
HappyEyeballsDialer stages verified IPv4/IPv6 numeric candidates over
the common Dialer, aborts losers and respects one caller timeout and
cancellation owner. An explicit ``SwooleDnsResolver`` is available on
Swoole/OpenSwoole host reactors, with the same numeric dialing and
address-policy boundary; see :doc:`outbound-handbook-3.0`.

Applications can call ``AsyncDnsResolver::forLoop($loop, $executor)`` once
when configuring a worker or host-owned runtime instance. It chooses native
coroutine DNS inside an active extension-backed ``SwooleLoop`` when the
native DNS API is available. Reuse the returned resolver for that owner.
Pass ``preferNative: false`` to force the bounded worker resolver or supply
``resolver:`` to use an existing resolver directly. The operator can require
native DNS by constructing ``SwooleDnsResolver`` explicitly, which fails
closed if the extension API is unavailable. A native query keeps its
admission until both family calls return, including after caller timeout
or cancellation. The host retains reactor ownership and the caller retires
the resolver and any supplied executor.

.. code-block:: php

   use Infocyph\Runwire\Executor\ProcessExecutor;
   use Infocyph\Runwire\Loop\SelectLoop;
   use Infocyph\Runwire\Network\AsyncDnsResolver;
   use Infocyph\Runwire\Network\Dialer;
   use Infocyph\Runwire\Network\HappyEyeballsDialer;

   // Start a separate TCP listener on localhost:8080 first.
   $loop = new SelectLoop();
   $executor = new ProcessExecutor($loop, 1, 4);
   $racer = new HappyEyeballsDialer(
       $loop,
       new Dialer($loop),
       new AsyncDnsResolver($executor),
   );
   $racer->connect('tcp://localhost:8080',
       static function ($connection, ?Throwable $error) use ($loop): void {
           $connection?->abort();
           // An application must report a failed dial.
           $loop->stop();
       });
   $loop->run();
   $racer->close();
   $executor->close();

.. code-block:: console

   vendor/bin/pest tests/AsyncDnsResolverTest.php tests/HappyEyeballsDialerTest.php

DNS failure, expired deadline, queued executor saturation or canceled
address races must settle once and not retain an orphan connection,
watcher or subprocess.

Retired native transports
-------------------------

Native HTTP/3 and QUIC are removed in 4.0. Generic UDP, verified TCP/TLS
and Unix transports remain available. See :doc:`upgrade-4.0`.

Ownership, hosts and failures
-----------------------------

Callers or execution hosts own the event loop, child executor and
connections. Cancel address races, close remaining sockets and retire
workers at request or worker shutdown. FPM, FrankenPHP, RoadRunner,
Swoole and OpenSwoole own their respective host process/reactor
lifetimes; no second supervisor may be started inside a hosted request.

Invalid endpoint, missing optional extension, TLS verification failure,
peer close, worker/connection quota exhaustion, cancellation/deadline
are separate terminal outcomes.
See the coroutine-network-3.0 and host-compatibility-3.0 guides for
ownership transfers, host matrices and remaining QA limits.

Optional public-address SSRF restrictions
-----------------------------------------------------------

OutboundAddressPolicy is opt-in on DialOptions(addressPolicy: ...).
It rejects private, reserved, loopback, link-local and mapped loopback IPs
**before** opening a numeric outgoing TCP socket, and compares the
kernel-reported remote IP against the exact validated DNS candidate
**after connect but before TLS and ownership handoff**. HappyEyeballsDialer
passes the same policy through all A/AAAA candidate attempts. An IP-based
policy rejects Unix-domain endpoints rather than pretending to validate
filesystem paths. Applications reaching trusted internal systems must not
enable this public-only policy and should use a separate explicit allowlist.

No implicit SSRF protection is asserted for dial calls without a policy;
HTTP redirect and cross-origin credential policies remain independent.


Explicit Linux socket activation
--------------------------------

The optional small native extension in ``native/runwire_native`` supports
service-manager-provided listening TCP, filesystem Unix stream, and
unconnected UDP endpoints on Linux non-thread-safe CLI PHP. Build it with
the deployed PHP toolchain; ordinary listeners do not require it.

.. code-block:: console

   cd native/runwire_native
   phpize
   ./configure --enable-runwire-native
   make

Load the resulting extension in the CLI configuration and use
``SocketActivation::supported()`` before enabling the capability. Call
``SocketActivation::fromEnvironment()`` immediately on process startup,
before creating processes, threads or other descriptor owners. Pass the
complete ordered canonical endpoint list; the original descriptors must
be numbered from 3, with the exact active process ID and descriptor count
in LISTEN_PID and LISTEN_FDS. Addresses are numeric IPv4/IPv6 or absolute
filesystem Unix paths; scoped IPv6 and abstract Unix sockets are not
supported. A manifest mismatch, connected UDP socket, duplicate socket,
wrong protocol or non-listening descriptor fails closed. Once adopted,
all descriptors are close-on-exec, original handles are closed, and
each index can be transferred only once.

.. code-block:: php

   use Infocyph\Runwire\Network\SocketActivation;
   use Infocyph\Runwire\Network\TcpListener;

   $activation = SocketActivation::fromEnvironment(['tcp://127.0.0.1:8080']);
   $listener = TcpListener::fromActivation($activation, 0);
   $activation->close(); // closes only sockets not transferred
   // Start and retire $listener using the existing listener lifecycle.

Managed native Server, StreamServer and DatagramServer definitions can
instead be registered using ``Runtime::listenActivated($server, $activation, $index)``.
The registered endpoint must exactly match the manifest. Runtime retires unclaimed sockets in its registered activation owners
before starting workers; close the owner if configuration or startup
fails before listener binding.
Service-manager ownership of bind options and Unix path permissions is
preserved; set ``UnixListenerOptions(unlinkOnClose: false)`` for a managed
Unix server. An inherited TCP socket can carry TLS with a ``tls://`` manifest
entry, OpenSSL support and the listener's explicit ``TlsOptions``. The
service manager binds the socket and the Runwire listener negotiates TLS
on accepted connections. Use an explicit ``tcp://`` manifest entry for
cleartext. Ordinary runtime and listener configuration also support binding
a socket directly.

Use ``SocketActivation::diagnostics()`` to report whether the process owns
the activation manifest and how many descriptors are unclaimed, transferred
or retired by the manifest. The diagnostic contains neither bound addresses
nor environment data. A listener remains responsible for a transferred
descriptor through its own shutdown lifecycle.

The native build and real descriptor/exec, direct listener and managed
portable and prefork runtime fixtures run in the dedicated GitHub Actions matrix.

