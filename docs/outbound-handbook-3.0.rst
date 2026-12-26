Outbound networking and HTTP clients
====================================

Separate dial, identity, protocol and ownership
-----------------------------------------------

Outbound connections require four independent decisions:

1. Which destination endpoint and IP addresses are allowed?
2. How is a nonblocking connection established and cancelled?
3. For TLS, which **original origin** and trust/ALPN policy must succeed?
4. Which application protocol owns the verified socket and when may it
   be reused?

Do not collapse these into a generic `connect()` that silently calls
blocking hostname resolution, drops TLS verification or retries a
mismatched origin over cleartext.

Numeric TCP and Unix dialing
----------------------------

`Infocyph\Runwire\Network\Dialer` uses loop-bound nonblocking
connection attempts for numeric TCP addresses and Unix-domain sockets.
`DialEndpoint` describes destination syntax, and `DialOptions` carries
timeouts, cancellation and optional verified TLS configuration. Each
callback completes once, and the caller owns a successfully handed-off
`Connection`. Pending count is bounded at construction.

.. code-block:: php

   <?php
   use Infocyph\Runwire\Loop\SelectLoop;
   use Infocyph\Runwire\Network\Dialer;

   $loop = new SelectLoop();
   $dialer = new Dialer($loop, maxPending: 16);
   $dialer->connect(
       'tcp://127.0.0.1:8080',
       static function ($connection, ?Throwable $error) use ($loop): void {
           if ($error !== null) {
               $loop->stop();
               return;
           }
           $connection->closeGracefully();
           $loop->stop();
       },
   );
   $loop->run();
   $dialer->close();

This is a sample of the ownership pattern, not a promise that a service
is listening at the example port. In production, propagate the error
to the calling scope, enforce a deadline, and handle cancellation
before making the connection available to other code.

Hostname DNS and Happy Eyeballs
-------------------------------

Name resolution is potentially blocking. The off-loop
`AsyncDnsResolver` works through bounded `ProcessExecutor` workers,
and `HappyEyeballsDialer` coordinates staggered verified IPv6/IPv4
attempts through the shared numeric `Dialer`.

For safe use, limit concurrent unresolved names, A/AAAA results and
outstanding address races. Distinguish timeout from NXDOMAIN, refused
connect and security rejection. Keep the original hostname even when
the actual socket reaches a numeric IP; TLS must verify the host the
application intended, not merely the resolved candidate.

Outbound TLS and HTTPS
----------------------

`TlsClientOptions` represents client-side origin verification, not a
server certificate context. The TLS handshake must validate the chain,
hostname and ALPN according to policy. Client authentication material
belongs to the explicit TLS identity. A failed certificate or peer-name
check must not cause fallback to HTTP or a different host.

A connection to an IP selected through DNS must still bind verification
to the original requested authority. Connection pooling must track
the same original origin and policy revision.

HTTP/1.1 outbound
-----------------

`Http1OutboundClient` performs a connected HTTP/1.1 exchange over
verified transport. Keep three separate layers in mind: framing,
connection creation and policy. `Http1ClientRequestWriter` and
`Http1ClientResponseParser` implement bounded wire operations.
`Http1PolicyClient` provides opt-in redirect/retry behavior for
supported bodyless methods; it is not a universal cookie jar or
transparent browser compatibility client.

Connection reuse is possible only after a fully framed response has
finished and the connection is safe for idle reuse. On ambiguous
framing, EOF or a protocol violation, close instead of pooling.

HTTP/2 outbound
---------------

`Http2OutboundClient` uses verified h2 ALPN and the HTTP/2 wire
contract. A single-request path is not automatically multiplexing.
The separate `Http2MultiplexConnection` supports shared-session
behavior subject to stream limits, flow credit, GOAWAY and
independently cancellable sibling requests. The same verified connection
can explicitly open an RFC 8441 WebSocket stream. Server push is unsupported.

Independent hyper-h2 reference tests provide stronger evidence than
connecting two Runwire implementations. Do not share one H2 session
across incompatible authority/trust contexts.

HTTP/3 outbound is removed in 4.0. Select HTTP/1.1 or HTTP/2 explicitly;
no implicit downgrade or WebTransport support is provided.

HTTP CONNECT and SOCKS5
-----------------------

An HTTP CONNECT or SOCKS5 tunnel negotiates a path; it does **not**
authenticate the final HTTPS origin. After a *cleartext* CONNECT is
established, Runwire can perform a distinct, verified TLS upgrade to
the intended origin. Validate SNI/hostname/trust/ALPN at this stage.

An HTTPS proxy already wraps the underlying PHP stream in TLS.
Runwire's current PHP stream layering does not provide certified
TLS-inside-TLS for that proxy plus a second HTTPS origin. This
combination intentionally fails closed; do not advertise it as a
working CONNECT configuration.

A proxy must be treated as a distinct trust boundary: proxy credentials
must not reach the target origin, redirects must not forward
origin secrets to a new host and DNS/IP allowlists must be rechecked
against the effective destination.

Pooling and leasing
-------------------

`BoundedConnectionPool` controls concurrent active leases and waiting
requests. It does not itself establish verified connections. An
admitted slot is permission to dial, **not** a socket. `IdleConnectionPool`
stores explicitly quiescent, validated connections, with bounded TTL
and idle capacity. `PoolIsolationKey` binds origin/protocol/TLS identity,
tenant and proxy route; a key hash is not authorization.

A connection is ineligible for pooling if any response bytes remain
unread, body framing is incomplete, GOAWAY forbids new H2 streams,
TLS policy has changed, the response requires close or ownership
of its watchers is ambiguous.

Cancellation and deadline checklist
-----------------------------------

* Use monotonic operation deadlines rather than wall-clock timeouts.
* Cancel pending DNS resolutions, address races, TLS handshakes and
  stream admissions when their request scope expires.
* Always propagate the terminal error exactly once.
* Hand a successful socket to one owner; close it on failed adoption.
* Never retry partially accepted non-idempotent work automatically.
* Account for queued bytes and slow peer behavior in capacity metrics.

Verifiable test commands
------------------------

.. code-block:: console

   vendor/bin/pest tests/DialerTest.php tests/HappyEyeballsDialerTest.php
   vendor/bin/pest tests/TlsClientDialerTest.php tests/Http2OutboundClientTest.php
   vendor/bin/pest tests/StreamRelayTest.php

For independent H2 interop, use the corresponding workflows
rather than assuming a local unit test covers external peers. See
:doc:`connection-policies-3.0`, :doc:`protocols-3.0` and
:doc:`security-handbook-3.0`.


Opt-in DNS coalescing and bounded cache

`Network\\CachedDnsResolver` composes `AsyncDnsResolver` through the small
`DnsResolverInterface` and may be injected into `HappyEyeballsDialer`.
Existing applications still receive the unmodified, non-caching resolver
when they construct the normal `AsyncDnsResolver` and `HappyEyeballsDialer`.

The cache is **per worker and per constructed tenant scope**. It uses a
bounded positive TTL (default 10 seconds, maximum 300 seconds), optional
negative TTL for explicit DNS no-address answers (default 1, maximum 30),
128 cached hosts, 64 concurrently pending hostnames and 256 per-caller
waiters by default. No shared global cache or stale-while-revalidate.
Coalesced callers have separate cancellation subscriptions and deadlines;
only the last departing waiter cancels the upstream resolution. Cache
hits are delivered deferred on the reactor. Dispose the cache on worker
drain and create a fresh cache after fork. The cache does **not** remove
`DialOptions::addressPolicy` preconnect and kernel-peer checks; TTL cached
DNS never authorizes bypassing SSRF controls, and DNS TTLs are operator
policy rather than authoritative upstream record TTLs.

The cache is independent of host-owned transport support and requires
the same off-loop `ProcessExecutor` as the default resolver. New test:
`tests/CachedDnsResolverTest.php`.


PSR-7 outbound metadata and explicit URI approval
-------------------------------------------------

`Interop\Psr\PsrMessageBridge::outboundRequest()` adapts bodyless PSR-7
requests. When `approvedUri` is omitted, conversion retains the request
URI and the outbound client requires an exact match in a configured
destination policy before sending. For a single fixed endpoint, you can
supply `approvedUri` from trusted application configuration.
The comparison includes scheme, hostname, port, path and query. Empty
and mismatched approvals fail before the request can be sent.

.. code-block:: php

   <?php

   use Infocyph\Runwire\Interop\Psr\PsrMessageBridge;

   $outbound = PsrMessageBridge::outboundRequest(
       $psrRequest,
       approvedUri: 'https://api.example.com/status',
   );

Configure a reusable destination policy through `ClientProtocolPolicy`.
It accepts a list of 1 to 256 complete URI strings from application
configuration. A configured policy applies to every send using it.

.. code-block:: php

   <?php

   use Infocyph\Runwire\Http\Client\ClientDestinationPolicy;
   use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
   use Infocyph\Runwire\Interop\Psr\PsrMessageBridge;

   $policy = new ClientProtocolPolicy(
       destinationPolicy: new ClientDestinationPolicy([
           'https://api.example.com/status',
           'https://api.example.com/health',
       ]),
   );
   $outbound = PsrMessageBridge::outboundRequest($psrRequest, $policy);

The immutable `ClientRequest::uriSource` field records how the current
URI was selected.

* `OutboundUriSource::PSR_REQUEST` — copied directly from the PSR request.
* `OutboundUriSource::PSR_APPROVAL_MATCH` — matched the caller-supplied approval.
* `OutboundUriSource::DIRECT` — specified when constructing a client request.
* `OutboundUriSource::REDIRECT` — resolved from a redirect response. A PSR
  redirect requires a configured policy match for the new URI.

Use this field for diagnostics. Configure the allowlist independently
from the request and authorize exact application routes. Use
`DialOptions::addressPolicy` when TCP candidate-IP and connected-peer
restrictions are needed. Keep TLS hostname verification enabled.
Connected H1/H2 exchanges and multiplex admission reject mismatch with
Runwire-recorded authenticated TLS peer identity before request publication.
Externally adopted sockets remain explicitly caller-verified.


Explicit cross-protocol outbound dispatch
-----------------------------------------

`Http\\Client\\HttpOutboundDispatcher` provides one callback-based
`send()` entry point for verified H1/H2 TLS-ALPN exchanges. Every request
receives an `OutboundHttpHandle` that owns a linked cancellation source
through final settlement. H1 reusable sockets are aborted on completion
unless retained by an independently qualified owning pool. Only the HTTP/1.1 and HTTP/2 enum values are accepted; no
implicit downgrade, plaintext fallback or cross-origin reuse is introduced.


Explicit bounded HTTP/1.1 keep-alive session
--------------------------------------------

An opt-in `Http\\Client\\PooledHttp1Session` combines the existing verified
`HappyEyeballsDialer`, `BoundedConnectionPool` and `Http1ConnectedExchange`
for a fixed HTTP origin and worker/tenant scope. The constructor requires an
explicit revisioned TLS trust identity when using HTTPS. TLS ALPN is fixed to
`http/1.1`; no H2 reuse or implicit downgrade is advertised. Each request
uses an H1-only protocol policy, owns cancellation and deadlines independently,
and can return a completely drained, keep-alive-eligible socket to the bounded
idle store. The pool rejects stale, buffered or foreign-identity connections,
stops admissions on close, and exposes bounded reuse/retirement counters.
Caller must reconstruct a new session after TLS trust policy, proxy route or
tenant changes. A live two-request same-socket regression with exact accepted
connection count is in `tests/PooledHttp1SessionTest.php`.

This is **H1 connection pooling only**, not a general H1/H2 automatic
pooled session manager. Keep the `HttpOutboundDispatcher` policy separate;
H2 multiplex sessions retain their own explicit lifecycle.


Unified explicit transport and reusable session routing
-------------------------------------------------------

The dispatcher can route strict H1 requests into a fixed
`PooledHttp1Session` and strict H2 requests into a caller-established,
verified and SETTINGS-ready `Http2MultiplexConnection`. Without injected
sessions it uses the verified H1/H2 ALPN dialer. Sessions belong to the
same worker/tenant trust scope and must be explicitly closed by their
owners. Per-request TCP dial/TLS overrides on injected sessions are
rejected. Completion disposes the request cancellation source and never
silently retains an unverified socket.


How to configure DNS coalescing safely
--------------------------------------

**What:** ``CachedDnsResolver`` shares one in-flight hostname lookup
between callers in the same owner, while preserving independent
per-caller cancellation and deadlines. **Why:** repeated simultaneous
lookups can overload the worker executor without improving freshness.

**When:** use it for predictable, repetitive external domains in one
worker and one tenant. Rebuild the cache after fork or a change in
tenant/trust boundary; it does not replace outbound address checks.

.. code-block:: php

   <?php

   declare(strict_types=1);

   use Infocyph\Runwire\Executor\ProcessExecutor;
   use Infocyph\Runwire\Loop\SelectLoop;
   use Infocyph\Runwire\Network\AsyncDnsResolver;
   use Infocyph\Runwire\Network\CachedDnsResolver;

   $loop = new SelectLoop();
   $executor = new ProcessExecutor($loop, 1, 8);
   $cache = new CachedDnsResolver(
       $loop,
       new AsyncDnsResolver($executor),
       ttl: 10.0,
       negativeTtl: 1.0,
       maxEntries: 128,
   );

   $cache->resolve(
       'example.com',
       static function (array $ips, ?Throwable $error) use ($cache, $executor): void {
           if ($error !== null) {
               fwrite(STDERR, $error->getMessage() . PHP_EOL);
           } else {
               echo implode(', ', $ips), PHP_EOL;
           }
           $cache->close();
           $executor->close();
       },
   );
   $loop->run();

This is a real DNS request and requires that the host permit DNS and
worker-process execution. The cache does not provide authoritative DNS
TTL tracking or cross-worker synchronization. Negative caching requires
an explicit ``DnsNoRecordsException`` from an upstream that can establish
a negative answer. The portable worker's empty address result may also
mean temporary resolver failure, so its generic failure is never negatively
cached based on message text. For deterministic
independent-cancellation and negative-cache tests run
``tests/CachedDnsResolverTest.php``. Enforce an address policy on each
numeric peer even if a cached DNS answer was previously permitted.


Selecting H1 or H2 without accidental downgrade
-------------------------------------------------

Choose the preferred protocol and allow fallback explicitly. A verified
TLS connection must negotiate an approved ALPN value. Unsupported H3
ALPN and host protocol metadata are rejected, never relabeled as H2 or H1.

.. code-block:: php

   <?php

   use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
   use Infocyph\Runwire\Http\Enum\ProtocolVersion;

   $h2 = new ClientProtocolPolicy(
       ProtocolVersion::HTTP_2,
       [ProtocolVersion::HTTP_2],
       allowFallback: false,
   );

Do not interpret policy objects as opened sockets.
``tests/HttpOutboundDispatcherTest.php`` and the independent hyper-h2
reference verify retained routing, peer and settlement contracts.

Native host DNS (opt-in)
-------------------------

The default resolver returns bounded numeric candidates through the
cancellable worker executor. On Swoole/OpenSwoole hosts an explicit
``SwooleDnsResolver`` uses the installed coroutine system
``getaddrinfo`` API for A and AAAA concurrently, without global hooks,
a worker subprocess, or synchronous fallback. Both families share a
single logical caller deadline. It validates numeric family-specific
answers, deduplicates them, and caps results at eight per family.

.. code-block:: php

   use Infocyph\Runwire\Network\Dialer;
   use Infocyph\Runwire\Network\HappyEyeballsDialer;
   use Infocyph\Runwire\Network\SwooleDnsResolver;

   // $loop is the caller-owned SwooleLoop in a hosted request.
   $resolver = new SwooleDnsResolver($loop, maxPending: 32, timeoutSeconds: 3.0);
   $dialer = new HappyEyeballsDialer($loop, new Dialer($loop), $resolver);

Keep resolver ownership within the host process and budget concurrently
admitted instances. Each admitted name reserves at most two native
coroutines. Cancellation or deadline expiry completes the caller once,
drops its callback and observers, and prevents late delivery. Admission
is retained until both native calls return: the host API cannot promise
interrupting an operating-system resolver operation, so the logical
deadline is enforced independently, not by prematurely releasing native
admission after a host timeout. A permanently stuck native operation
reduces available capacity instead of allowing unbounded replacement.
Close the resolver when its owner ends; it does not stop the host or
close unrelated DNS work. The worker resolver and optional cache are
still available, including using the cache over the native resolver.

The existing Happy Eyeballs numeric connect path applies the same
pre-connect candidate and connected-peer address policy to either resolver.
An ext-event DNS connect is not a substitute for this standalone lookup
contract. The backend requires the relevant host extension and APIs;
construction fails closed on unsupported hosts. Generic native/host
qualification is still required for the release.

References: https://www.php.net/manual/en/class.eventdnsbase.php,
https://www.php.net/manual/en/eventbufferevent.connecthost.php and
https://openswoole.com/docs/modules/swoole-coroutine-getaddrinfo

DNS cache retirement independently removes caller observers, deadline/deferred
handles and orphaned upstream jobs. A failed native retirement retains only
its handle, not the caller callback. Cancellation retains its original
reason; successful results fail closed when their retirement fails.
``retirementPending()`` exposes unresolved ownership; close or the next
admission retries it, and new work is rejected if recovery fails.

Pool waiters have a monotonic expiry checked before granting a lease,
independent of native timer delivery. Global FIFO applies across isolation
keys, including release callbacks. A failed idle retention does not prevent
independent dispatch of queued acquisitions; the initiating failure remains
primary. The pool does not guarantee equal per-tenant throughput under
unequal arrival rates and lease durations.

Idle borrowing also performs a non-consuming, zero-time native read
readiness probe. A readable socket (including EOF), or a failed probe,
is discarded rather than reused even when the loop has not dispatched its
read event. TLS control traffic may conservatively cause a reuse miss;
select descriptor limits also cause safe misses rather than unsafe reuse.
This does not eliminate the race with traffic arriving after the probe.

A released admitted lease whose socket retirement fails still occupies
its original active capacity until retirement succeeds. Both pool types
expose explicit recoverRetirement() for retained native handles without
closing healthy idle entries. The active pool resumes FIFO admission after
recovery. Invalid unadmitted sockets do not acquire pool quota; if their
abort throws, their submitting caller must retain cleanup ownership.

Native direct TLS authority binding
-----------------------------------

Native direct TLS dials record the authenticated hostname, trust policy and
original TCP port. Established H1/H2 exchanges reject a URI for another
port before request admission, even if the certificate covers its hostname.
Idle-pool admission likewise rejects known port mismatches. TLS after an
explicit caller-selected tunnel still relies on the caller's target-port
binding for externally adopted tunnels. Successfully negotiated native
CONNECT/SOCKS5 tunnels now transfer the target port to the authenticated
origin; the outer proxy socket port is never used for that purpose. Externally
adopted streams remain caller-verified. Automatic session management must
require complete origin provenance rather than assume it for adopted sockets.

Scoped automatic HTTP/2 pooling
-------------------------------

``PooledHttp2Session`` is an explicit same-origin, tenant-owned H2 pool.
Configure the origin, opaque scope, revisioned TLS policy, physical socket
limit, peer-bounded stream capacity, waiter limit, idle TTL and queue wait
budget. No per-request TLS override or adopted socket enters this owner.
Use ``HttpOutboundDispatcher::pooled()`` for strict H2 requests without
changing the published dispatcher constructor. The factory returns a separate
``PooledHttpDispatcher``; non-strict H2 requests keep the legacy dispatch
path and do not implicitly use the H2 pool.
Each pool admits waiting requests in FIFO order with independent cancellation.
GOAWAY stops new streams on that connection. Accepted streams at or below
the peer's last stream ID can finish. Queued requests use available capacity
on another connection. The pool does not replay a refused stream.

With ``HttpSessionManager::registerDynamic()``, negotiated H1 and H2 sockets
share physical quotas. The idle interval starts at final exchange settlement.
Admission checks expiry even if the timer has not run yet. If the loop rejects
an idle timer, the pool retires the socket and reports the failure. A failed
native cancellation keeps its reservation until cleanup succeeds. Retry
``close()`` after a cleanup failure before dropping the loop.

Both proxy protocols share callback, deadline, cancellation and retirement
ownership while retaining their distinct wire parsers. Terminal settlement
attempts each cleanup action independently and preserves the first failure.
A failed claim never aborts a different callback owner. A successfully
negotiated cleartext tunnel can transfer its target port to verified TLS;
remote proxy egress and routing are still trusted, and encrypted proxy
nesting is still unsupported. Automatic proxy selection and pooled proxy
routes are not provided by this lifecycle.

Explicit HTTP content coding
----------------------------

By default the client exposes representation bytes after transfer framing,
not implicitly decoded content. Content-Encoding and Content-Length remain
about the received representation. Runwire 4.2 adds explicit streaming gzip
with optional ext-zlib: use ``ClientRequest::withGzipBody()`` for a single-use
upload and ``ClientGzipResponse`` for response decoding. The client does not
add Accept-Encoding automatically. Compressed and decoded sizes, native
input slices and work per turn are bounded; invalid or incomplete members
fail terminal completion. Cancellation retires an advanced encoder without
silent replay. See :doc:`protocols-3.0` for the adapters and wire semantics.

WebSocket compression
---------------------

Native HTTP/1 and HTTP/2 WebSocket sessions support explicit RFC 7692
per-message deflate with the optional native zlib extension.
Set ``(new WebSocketOptions())->withCompression(true)`` on both roles to opt in.
Only the profile with both ``server_no_context_takeover`` and
``client_no_context_takeover`` is selected; alternate window parameters
and context takeover are not enabled. A server may decline an offer, in
which case the client continues with ordinary uncompressed messages.
An unsolicited or incompatible response extension is rejected.

Use ``WebSocketSession::compressionNegotiated()`` to inspect the actual
negotiation. ``sendCompressedText()`` and ``sendCompressedBinary()`` explicitly
compress a bounded complete message. Existing sendText, sendBinary and
sendMessageFragment remain uncompressed, including when deflate is
negotiated. Never combine secrets and attacker-controlled text in the
same compressed message. No compression is attempted without opt-in.

Incoming messages may be fragmented, including interleaved ping/pong and
close frames. RSV1 is legal only on the initial compressed data frame;
continuation/control RSV1 and RSV2/RSV3 remain protocol errors.
The raw inflate context is message-owned, accepts bounded native input
slices, checks cumulative wire and decoded bytes, reserves a conservative native
context allowance under the worker byte budget, and is cleared at message end or closure. At most one compressed frame is processed in each reactor dispatch turn. Text is UTF-8 validated after
decoding and delivered through the ordinary message or chunk interface.
The independent ws/wss fixture exercises both negotiation directions and
fragmented peer messages. Native upgrade support does not imply upgrade through a host-managed response writer.

HTTP/2 WebSocket boundaries
---------------------------

Runwire 4.2 implements native inbound RFC 8441 extended CONNECT when the
server explicitly enables ``Http2Limits::withWebSocketConnect()``. The
server advertises SETTINGS_ENABLE_CONNECT_PROTOCOL, validates the websocket
pseudo-field and accepts via ``WebSocketUpgrade::accept()``. A successful
upgrade returns status 200; the WebSocket owns only its stream, including
flow credit, cancellation and close. Sibling streams retain independent
lifetimes. The same browser-Origin, subprotocol and authorization policies
apply as in H1. See :doc:`protocols-3.0` for the server contract.

``WebSocketClient::connect()`` performs outbound HTTP/1.1 ws/wss. For an
established ``Http2MultiplexConnection`` on verified TLS with ALPN ``h2``,
use ``openWebSocket()`` explicitly from the caller that owns the connection.
Wait for its peer SETTINGS, and admit the tunnel only while
``webSocketConnectAvailable()`` is true.

.. code-block:: php

   use Infocyph\Runwire\Http\Client\ClientRequest;
   use Infocyph\Runwire\WebSocket\WebSocketSession;

   // $multiplex owns a verified TLS+h2 connection and has peer SETTINGS.
   $id = $multiplex->openWebSocket(
       new ClientRequest('CONNECT', 'https://example.com/events'),
       static function (WebSocketSession $session): void {
           $session->sendText('subscribe');
       },
       static function (?Throwable $error): void {
           if ($error !== null) {
               error_log($error::class);
           }
       },
       ['events'],
   );

The CONNECT target uses the connection's verified HTTPS origin, with an
empty HTTP request body. Specify offered subprotocols and optional deflate
during admission. The request deadline covers the handshake. Its
cancellation token remains bound to the stream through retirement. The
returned ID also supports an explicit ``$multiplex->cancel($id)``.
HTTP and WebSocket streams share the connection's HPACK contexts and
stream budget. Each stream retains its own flow credit, cancellation and
completion. The caller supplies the connection and retains its lifetime
and tenant/trust partition. This entry point sends one CONNECT on that
connection. An unsupported peer fails admission and a rejected handshake
completes with an error, without another dial or credential replay.

Trailer fidelity and limits
---------------------------

Native H1 chunked and H2 END_STREAM request trailers expose ordered,
repeated end-to-end metadata through RequestBodyInterface::trailers()
after body completion. Shared trailer validation rejects late routing,
framing, authentication, cookie and content-processing fields on H1/H2
inbound requests, H1 outbound uploads and H1 response parsing. Custom
metadata is not merged into initial headers. The standalone H1 response
parser exposes trailers; high-level client completion callbacks do not.
The current H2 client response parser rejects trailing header blocks,
while native response writers expose only final body chunks, not trailer
emission. Hosted adapters do not claim native trailer fidelity. Never
infer wire trailers from consumed host metadata or a Trailer declaration.
Full outbound H2 and server response trailer support needs a separately
qualified additive writer/stream contract. No silent reconstruction.

Bounded session partitions
--------------------------

``HttpSessionManager`` provisions exact tenant/origin/protocol partitions
using the existing H1 and H2 owners. Register the trust revision and dial
policy before admission; a request cannot introduce a new origin or
replace a registered trust policy. Reservations are hard conservative
capacity partitions, not shared dynamic permits: H1 counts its maximum
active plus idle slots, H2 counts every physical slot. All three global,
per-tenant and per-origin limits must permit registration. The number of
partitions is bounded by the reservation ceiling, and each uses its
existing finite FIFO queue. No automatic fallback is attempted for a
mixed-version policy; use the existing negotiated one-shot client for
that policy. Rotate the owner on trust-policy changes, and close it before
the caller-owned dialer. The manager is process-owned, not a cross-worker
pool. Happy Eyeballs candidate sockets and DNS workers retain their own
separate limits; reservations are not a universal OS descriptor ceiling.

Use ``HttpPolicyClient::startPooled($manager, $tenant)`` to share the
existing redirect, retry and Retry-After runner across registered strict
H1/H2 partitions. The same loop and dialer are required. Fixed session
policy cannot be overridden by per-call DialOptions; deadline and token
belong to the request. Every redirect must pass the destination policy
and resolve to a registered partition for the same tenant. The terminal
callback receives null for its connection argument; the manager, not the
policy runner or consumer, retains or retires the connection. Existing
``start()`` retains the one-shot contract.

Connection, admission and exchange deadlines
--------------------------------------------

``DialOptions::connectTimeoutSeconds`` bounds a physical dial (including
TLS); its token/deadline controls end at connection handoff. The request's
absolute monotonic deadline and token apply across DNS, pool wait, stream
admission, response and policy retries/redirects. A pool's own queue wait
cap and H2 SETTINGS deadline are separate. Each admitted native H1 or H2
exchange has the existing ten-second absolute response cap, now computed
by one shared owner against the shortest remaining logical deadline.
Queueing or redirecting cannot reset the original absolute deadline.
The response cap is not an idle timeout and is not configurable per
request in the frozen 4.x constructor contract. Retry-After remains
conservatively bounded by the supplied dial deadline as well as the
logical deadline. No new polling timers or public signature changes.

Outbound WebSocket upgrade ownership
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The outbound HTTP/1.1 upgrade accepts only credential-free ws/wss origins,
verified WSS peer identity and HTTP/1.1 ALPN policy. A 101 response must not
carry HTTP body framing or unsupported extensions. One upgrade owner settles
once, revokes its completion consumer and retires timers, close observers and
cancellation subscriptions independently. Admission or cleanup failure aborts
the socket rather than publishing a partly transferred session. Native and
independent peer qualification remain required before stable graduation.

An encrypted proxy transport that has entered a CONNECT/SOCKS5 tunnel is
not an authenticated HTTP origin, even if the requested origin matches the
outer proxy certificate. Connected HTTP exchanges reject that role. The
negotiated tunnel target port is immutable and further proxy negotiation
on the same transferred socket is rejected before any credentials or
request bytes are emitted. Cleartext tunnels can still perform the existing
separate verified origin TLS handshake; arbitrary nested proxy chains are
not supported by these single-hop adapters.

The first successful pool admission binds the physical connection to its
complete opaque partition identity for the rest of its lifetime. Borrowing
a socket or transferring it to another pool does not reset this provenance.
A different tenant, TLS revision, endpoint or proxy route cannot relabel it.
Unpooled connections do not allocate identity entries. Raw negotiated
proxy tunnels cannot be pooled before a separate verified origin transfer;
first-time adopted socket provenance and explicit trust revisions remain
caller responsibilities.

Verified client TLS applies the complete SSL policy through PHP's native
bulk stream-context setter. Peer and hostname verification, explicit trust,
client identity, TLS versions and ALPN remain unchanged. The operation is
still inside the existing failure boundary; no unverified socket is exposed.

Every redirect removes hop-specific request fields, including fields named
by any Connection header, before replay through H1 or H2. Same-origin
end-to-end credentials remain eligible unless nominated as hop-specific;
explicitly authorized cross-origin redirects retain only the existing
non-sensitive allowlist, minus any nominated names.

Direct PooledHttp1Session retains its existing metric-enabled default; use
``PooledHttp1Session::withoutMetrics()`` to avoid optional timing and counter collection.
The session manager's private H1 partitions disable unused optional metrics,
matching its H2 partitions. Current occupancy and admission limits are not
optional instrumentation and remain available and enforced.

WebSocket incremental messages
------------------------------

For messages larger than one frame, register ``onMessageChunk(callable)``
prior to delivery instead of ``onMessage()``. Streaming mode is fixed for the
session; subsequent whole-message registration does not replace it. The callback receives the
session, raw bytes, binary flag and final flag. Chunks before final are
provisional (text code points may span chunks); only a final callback
confirms that the entire message passed validation. Discard provisional
consumer state on close or protocol failure. The configured frame and
message ceilings still apply; the session does not assemble the full
streamed message in memory.

Use ``sendMessageFragment($bytes, $binary, $final)`` for incremental output.
The message type must stay fixed until final. Retry the same fragment if
the returned write result is rejected; wait for drain when pressured.
Do not interleave a second data message; ping/pong and close remain allowed.
Close the connection to abandon a partially transmitted message. This fragment API does not itself compress messages; use the explicit
compression API for a bounded complete message.

HTTP/2 incremental uploads
--------------------------

The existing ``ClientBodySourceInterface`` works with verified H2 one-shot,
negotiated and fixed-origin pooled transports. A source supplies at most the
requested number of bytes and reports EOF before trailers become available.
Streaming framing is serializer-owned: do not supply Content-Length or
Transfer-Encoding. The current upload ceiling is 16 MiB per request; H2
reads no more than 8 KiB at once, and only within peer connection and stream
credit. Trailing fields must satisfy the shared trailer policy and the H2
8 KiB/100-field bound. An early final response or cancellation retires upload
production; replay remains disabled for streaming bodies.

For temporarily starved producers, implement ``ClientBodyReadyInterface``.
Its subscription signals when bytes or EOF become available and returns an
idempotent nonthrowing unsubscribe callback. Both H1 and H2 transport owners
revoke the consumer on termination. Already connected exchanges also expose
``resumeUpload()``; an H2 multiplexer can resume a specific stream. No
producer should poll or block the reactor. Independent H2 upload and sustained
backpressure qualification remain release requirements.

Response trailers
-----------------

Pass a ``ClientResponseBodyObserver`` as the existing body callback to receive
validated terminal trailers separately from body bytes. The trailer callback
runs before successful request completion, after the complete response framing
and declared length have been validated. Redirect/retry intermediate trailers
are not forwarded. A trailer callback failure is reported as request failure,
not a retry or an unrelated sibling failure. Multiplexed H2 header/body consumer
failures likewise settle only their stream after wire validation, preserving shared
HPACK state and connection receive credit. Existing body-only callbacks are
unchanged. HTTP/2 DATA padding consumes wire credit but is never delivered as
application content. Use the separate pull exchange below for consumer-controlled backpressure.

Dynamic managed sessions
------------------------

``HttpSessionManager::registerDynamic()`` provisions an immutable tenant/origin
route with an explicit ``ClientProtocolPolicy`` and (for HTTPS) a revisioned
TLS policy identity. The requested ordered ALPN offer must match the configured
TLS options exactly. The existing ``send()`` and ``HttpPolicyClient::startPooled()``
use the registered route for every authorized request and redirect. A negotiated
H1 socket is used exclusively for one request at a time, while H2 uses bounded
multiplexed streams. Plaintext is allowed only for explicitly enabled strict H1.
No redirect copies a source route's trust to another origin.

Dynamic routes consume global, tenant and origin physical permits only before
opening a socket, retaining them through dial, SETTINGS, use, idle and retirement.
The oldest eligible queued partition obtains the next permit. An already served
idle slot yields when another eligible partition needs its quota; active work
finishes without forced eviction. Fixed registrations retain their existing
conservative reservations and share the same quota ledger. Consequently those
fixed reservations cannot be borrowed by dynamic routes. Close all sessions
before rotating any certificate, trust or address-policy revision. No proxy
connection pooling or cross-origin coalescing is implied by this contract.


Pull-driven HTTP response streaming
-----------------------------------

Use ``ClientPullExchange`` inside the owning coroutine scope when the
application must consume the response at its own pace. It implements
``ClientExchangeInterface`` over the existing outbound dispatcher (including
its explicitly configured H1 and H2 sessions and pooled dispatcher), or a
registered session manager with an explicit tenant, and
returns a ``ClientResponseInterface`` at the final response head. The body
implements the same ``RequestBodyInterface`` used by inbound HTTP.

.. code-block:: php

    $exchange = new ClientPullExchange($scope, $dispatcher);
    $response = $exchange->send($request);
    try {
        $body = $response->body();
        $done = $scope->deferred();
        $body->onData(static function (RequestBodyInterface $body) use ($sink): void {
            $sink($body->read());
        });
        $body->onEnd(static function () use ($done): void {
            $done->resolve(null);
        });
        $done->future()->await();
        // eof() or read() reports a terminal transport error after buffered bytes.
        $body->eof();
        $trailers = $body->trailers();
    } finally {
        $response->close();
    }

All body reads are nonblocking: an empty read before EOF means more
data may arrive. Register data/end notifications instead of polling.
These notifications execute on the owning reactor and must not block or
suspend it. The pull owner automatically closes abandoned responses when
its scope shuts down. Explicit close discards unread data and cancels
the owning exchange; it never cancels unrelated H2 streams.

The per-response buffer is limited to 65,535 bytes. H1 stops socket reads
at the high watermark and resumes below the low watermark, preserving
the existing bounded transport queue. H2 returns connection credit for
validated wire bytes, including padding, while stream credit is returned
only for padding and bytes the caller has consumed. Slower streams do
not consume another stream's advertised receive window. Terminal errors
are observable through body reads/EOF after already-buffered bytes drain;
trailers are only published on successful framing. The returned version
is the negotiated protocol. The callback streaming and explicit gzip
adapters remain available, and no transparent HTTP retry or decompression
is introduced by the pull owner.
