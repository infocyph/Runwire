Inbound servers: HTTP, TCP, Unix, UDP and WebSocket
===================================================

Overview and supported transport boundary
-----------------------------------------

Runwire accepts TCP byte streams, Unix-domain byte streams and UDP
datagrams, and can serve HTTP/1.1, HTTP/2, HTTP/1.1 WebSocket upgrades and opt-in HTTP/2 WebSocket CONNECT.
Each transport has distinct message boundaries, admission costs and shutdown
behavior. Native HTTP/3, QUIC and WebTransport are removed or excluded in 4.0.

The common developer entry is `Runtime::create()->listen()->run()`,
with `Server` for HTTP, `StreamServer` for framed TCP/Unix services,
and `DatagramServer` for UDP. The authoritative runnable example is
`tests/fixtures/portable_native_acceptance.php`.

HTTP server startup
-------------------

.. code-block:: php

   <?php
   use Infocyph\Runwire\Runtime;
   use Infocyph\Runwire\Server;

   $server = Server::http('127.0.0.1:8080', $requestHandler, 'api');
   $runtime = Runtime::create();
   $runtime->listen($server)->run();

`$requestHandler` is an application-supplied handler obeying Runwire's
request and response-writer contract. Always complete or explicitly
cancel the response writer; merely returning from a callback does not
prove that its queued wire bytes were delivered. Source-backed handler
examples are in `tests/fixtures/portable_native_acceptance.php` and
the complete :doc:`feature-workflows-3.0` walkthroughs.

Binding addresses and port ownership
------------------------------------

Bind to loopback during local development. Production bind addresses
are operator decisions: `0.0.0.0` exposes the interface to the network,
while loopback allows reverse-proxy isolation. Verify dual-stack IPv6
behavior; do not infer IPv6 availability from IPv4 success. Unix socket
paths require permissions, cleanup and an explicit serving user/group.
For prefork workers, distinguish a listener bound before fork from a
listener already started on a specific reactor. An active inherited
listener must not be manipulated from the wrong PID.

HTTP/1.1 request handling
-------------------------

HTTP/1.1 framing requires bounded request lines, header fields, chunk
metadata and message bodies. A slow client is not free: each partially
received message occupies buffers, timers and often a connection slot.
Reject oversized or malformed data before it reaches the application.
Honor HTTP keep-alive only when parser and response framing are complete.
Never reuse a connection with unread bytes, ambiguous length, incomplete
trailers or an unexpected protocol upgrade.

HTTP/1.1 connection and parser coverage is available
through:

.. code-block:: console

   vendor/bin/pest tests/Http1ConnectionTest.php tests/Http1ClientWireTest.php

HTTP/2 server and streaming
---------------------------

HTTP/2 multiplexes request streams over a connection; do not equate
one socket with one request. The server owns one HPACK decode context
and stream registry per connection. Flow-control updates must follow
real byte consumption rather than speculative acceptance, except for the
initial protocol window grant. The default stream and connection receive
windows remain 65,535 bytes. Explicitly increasing
``Http2Limits::maxPendingBodyBytesPerStream`` advertises the configured
stream capacity (capped at the HTTP/2 31-bit limit) and grants an initial
connection window up to that capacity, capped by the configured shared
worker budget when present. This is not a memory reservation; the existing
actual queued-byte and body-size limits continue to apply. Smaller stream
buffers reduce the stream window without attempting to reduce HTTP/2's
mandatory initial connection window. Independent
RST_STREAM and GOAWAY handling should not corrupt sibling streams.

Graceful drain sends GOAWAY with a last accepted stream ID, stops new
stream admission and allows already accepted responses to finish within
a bounded policy. Cancellation of one stream does not imply aborting the
entire shared connection. Check the independent reference workflow for
real hyper-h2 behavior rather than relying only on self-generated frames.

.. code-block:: console

   vendor/bin/pest tests/Http2ConnectionTest.php tests/Http2AbuseTest.php

Public HTTP/3
--------------

Native HTTP/3 is removed in 4.0. Use an independent edge proxy with
HTTP/1.1 or HTTP/2 upstream. DatagramServer is unchanged; ordinary UDP
is not QUIC.

WebSocket upgrades
------------------

The H1 upgrade is an explicit protocol transition: validate the method,
`Upgrade` and `Connection` headers, version/key, and any negotiated
subprotocol. WebSocket frames require correct masking by direction,
continuation/fragment handling, close-code validation, ping/pong and
message-size bounds. Backpressure applies to the WebSocket message
queue, not just the TCP write buffer. Explicit no-context-takeover
per-message deflate is opt-in on both roles; see :doc:`outbound-handbook-3.0`
for negotiated profile, encoded/decoded bounds, and disclosure guidance.

The outbound WebSocket client is separate from the inbound upgrade.
For native HTTP/2, set the server's ``http2`` constructor argument to
``new Http2Limits()->withWebSocketConnect()``. Use normal verified TLS with
ALPN h2 for browsers. Route the validated CONNECT request using its target
and ``$request->extendedProtocol()``, then call the same
``WebSocketUpgrade::accept()`` with an explicit Origin policy. A rejected
request remains an HTTP response; approval returns status 200 and transfers
only the logical stream to the WebSocket owner. Closing/resetting that
stream cannot close a sibling. The setting is disabled by default.
Outbound callers can use the HTTP/1.1 client or open an explicit extended
CONNECT stream on verified H2. See :doc:`outbound-handbook-3.0`.

Framed TCP and Unix streams
---------------------------

A TCP read may yield fewer or more bytes than one logical application
message. `StreamServer` uses a framing codec contract to distinguish
complete application frames from partial transport reads. Application
handlers must not interpret one read callback as exactly one packet.
Apply maximum-frame and unread-buffer limits to hostile peers.

Unix sockets inherit filesystem permissions, path ownership and stale
socket cleanup concerns. A Unix-domain socket can serve local IPC; it
does not provide automatic authentication solely because it avoids an
IP address. Restrict path access and verify the connecting peer when
the application's trust model requires it.

UDP message processing
----------------------

Each datagram is an independent message. There is no ordered stream
state, no TCP-style retry or global connection close. Bound datagram
sizes, origin policy and per-peer ingress rates. Validate that the
application explicitly handles truncation, duplicate deliveries,
spoofed source addresses and datagram drops.

Real protocol acceptance
------------------------

.. code-block:: console

   php tests/fixtures/portable_native_acceptance.php
   php tests/fixtures/portable_optional_protocol_acceptance.php
   php tests/smoke/native_mixed_peer_smoke.php

The first command exercises portable HTTP/TCP/Unix/UDP. The second
tests conditional protocol behavior, including explicit unavailability.
The third requires native process capability and exercises mixed
protocol lifecycle under worker faults. Passing one does not imply the
others, and none replaces the frozen release-wide independent peer
certification.

Common inbound failures
-----------------------

.. list-table:: Symptom and first inspection
   :header-rows: 1
   :widths: 28 72

   * - Symptom
     - Check first
   * - Bind refused
     - Interface/port permissions, duplicate listener, Unix path owner
   * - TLS handshake abort
     - Server certificates, ALPN, trust configuration, handshake timeout
   * - Accepted H2 sibling lost
     - GOAWAY state, per-stream reset, output queue, drain timeout
   * - WebSocket closes after upgrade
     - Framing, direction mask, ping/pong, configured message ceiling
   * - High RSS during slow clients
     - Request limits, connection count, outstanding stream body queues
   * - Stale worker after reload
     - Readiness generation, stop reason, process reaping and grace deadline

Read :doc:`configuration-reference-3.0` for limits and
:doc:`supervision-handbook-3.0` for lifecycle details.


Full WebSocket echo server with an explicit Origin allowlist
------------------------------------------------------------

**What:** an HTTP/1.1 request upgrades to a bidirectional WebSocket
session with an independent message and close lifecycle. **Why:** the
application must authorize the handshake before switching protocols.
**When:** choose this for an interactive H1 browser/client connection,
or adapt the same authorized upgrade callback for a native H2 server using
``Http2Limits::withWebSocketConnect()``. This example configures H1.

Save as ``websocket.php`` in the repository root:

.. code-block:: php

   <?php

   declare(strict_types=1);

   require __DIR__ . '/vendor/autoload.php';

   use Infocyph\Runwire\Http\HttpRequest;
   use Infocyph\Runwire\Http\ResponseWriterInterface;
   use Infocyph\Runwire\Runtime;
   use Infocyph\Runwire\Server;
   use Infocyph\Runwire\WebSocket\WebSocketMessage;
   use Infocyph\Runwire\WebSocket\WebSocketSession;
   use Infocyph\Runwire\WebSocket\WebSocketUpgrade;

   $server = Server::http(
       '127.0.0.1:8080',
       static function (HttpRequest $request, ResponseWriterInterface $writer): void {
           $session = WebSocketUpgrade::accept(
               $request,
               $writer,
               originPolicy: static fn(string $origin, HttpRequest $request): bool =>
                   $origin === 'http://127.0.0.1:8080',
           );
           if (!$session instanceof WebSocketSession) {
               return;
           }
           $session->onMessage(
               static function (WebSocketSession $session, WebSocketMessage $message): void {
                   $result = $message->binary
                       ? $session->sendBinary($message->data)
                       : $session->sendText($message->data);
                   if (!$result->accepted()) {
                       $session->close(1011, 'write rejected');
                   }
               },
           );
       },
   );

   Runtime::create()->listen($server)->run();

Test a real client with an explicitly matching ``Origin`` header and
validate that a different origin is rejected. The server intentionally
allows only one local origin; replace it with application-owned allowed
origins plus authentication in deployment. Accepted output can still
be backpressured or canceled. Frame masking, fragmentation, ping/pong,
message ceilings and closing are exercised by:

.. code-block:: console

   vendor/bin/pest tests/WebSocketIntegrationTest.php
   vendor/bin/pest tests/WebSocketBackpressureAcceptanceTest.php

Do not infer support for WebTransport or H2 WebSocket from this
HTTP/1.1 upgrade example.


Full UDP echo: datagrams are not byte streams
---------------------------------------------

**What:** each ``Datagram`` carries one sender address and a payload.
**Why:** UDP has no TCP-style ordered connection or framing stream.
**When:** choose it when the application tolerates or handles loss,
duplicates, reordering and untrusted source addresses.

Save as ``udp.php``:

.. code-block:: php

   <?php

   declare(strict_types=1);

   require __DIR__ . '/vendor/autoload.php';

   use Infocyph\Runwire\DatagramServer;
   use Infocyph\Runwire\Network\Datagram;
   use Infocyph\Runwire\Network\DatagramListener;
   use Infocyph\Runwire\Runtime;

   $server = DatagramServer::udp(
       '127.0.0.1:9001',
       static function (Datagram $message, DatagramListener $listener): void {
           if ($message->payload !== 'ping') {
               return;
           }
           $listener->sendTo('pong', $message->peerAddress);
       },
       'udp-example',
   );
   Runtime::create()->listen($server)->run();

Send an actual ``ping`` payload from a local UDP client and verify
``pong``. Some versions of ``nc`` have differing UDP timeout flags;
the repository's own portable acceptance fixture provides a
version-independent validated network round trip:

.. code-block:: console

   php tests/fixtures/portable_native_acceptance.php

Do not use this echo example for Internet-exposed reflection services:
validate sender permissions and add rate/size limits. Ordinary UDP
packets are **not QUIC or HTTP/3**; no stream or TLS identity exists.

HTTP/1 line-buffer scanning uses native substring search within existing
queue chunks, including CRLF split across two chunks.
An unsuccessful delimiter search resumes at newly appended chunks; front
consumption resets the cursor. Fragmented lines do not repeatedly scan the
entire accumulated prefix. It materializes only
the completed line and consumes the delimiter separately. Exact-limit
lines accept a trailing CR while waiting for LF; longer lines are still
rejected with the applicable request/header/chunk limit status. Shared
byte accounting, input bounds and parser step budgets remain unchanged.
Comparative allocation and throughput qualification is separate.

All native and hosted response writers fold Content-Length fields through
one canonical validator. Matching decimal representations are accepted;
conflicting, nondecimal or overflowing declarations are rejected before
writer state or wire output is committed. The native writers retain their
protocol-specific header rules and framing while avoiding temporary arrays
of lengths and duplicate conflict scans. Diagnostics now use the same
canonical error text on every writer; invalid input may fail at its first
conflicting field instead of scanning later malformed fields.

HTTP/1 parser continuations have one logical deferred handle per connection.
New read readiness does not bypass an outstanding continuation; the parser
resumes within its configured step budget. Closing the connection revokes
and cancels that handle. Pipelined responses retain request order while
other ready connections can run. Backend-specific fairness under native
load remains part of independent qualification.

The native HTTP/1 request parser requires exactly one Transfer-Encoding
field containing a single chunked coding. Empty list elements and duplicate
fields are rejected rather than normalized. HTTP method names are
case-sensitive, including CONNECT and OPTIONS target-form rules. HTTP/2
request paths reject unescaped whitespace, control characters and fragments.
These strict parsing rules deliberately favor consistent admission over
permissive normalization. Independent differential qualification is separate.

HTTP/2 response scheduling resumes a budget-limited DATA flush through one
owned deferred continuation, even if the socket never reaches its pressure
watermark. Stream rotation preserves sibling progress. Flow-credit stalls
stop continuations until a real WINDOW_UPDATE or transport event, and
connection cleanup revokes outstanding deferred work.

HTTP/2 empty DATA and padding-only DATA do not refresh the stream idle
deadline. Actual request body bytes and completion remain progress events;
padding still participates in normal flow-credit accounting. This prevents
nonproductive uploads from indefinitely retaining an idle stream.

The HTTP/2 control work budget also charges PRIORITY and GOAWAY frames.
Only WINDOW_UPDATE may use bounded credit earned by accepted outbound DATA,
including compact one-shot responses. Other control traffic cannot spend
that credit.

HTTP/2 early final responses stop delivery to the application, not inbound
framing validation. Discarded DATA continues to count against the body
limit and declared Content-Length; padding is excluded from content length.
Flow credit remains accounted for on discarded payloads.

HTTP/2 deferred parser turns use the same connection-error boundary as
read-ready turns. Malformed frames and exhausted control budgets reached
after a parser yield generate the same GOAWAY error, rather than throwing
through the reactor. A continuation checks its own handle before running.

HTTP/2 DATA rejected after remote closure still debits the connection
receive window, but its discarded bytes are immediately credited back to
that connection only. Closed streams cannot permanently consume receive
credit needed by sibling streams.

Response enqueue activity is recorded before flushing frames that may
synchronously retire the HTTP/2 stream. An asynchronous application end
cannot recreate an idle timer after stream cleanup.

Outbound HTTP/1 and HTTP/2 response decoders accept up to 16 informational
responses before the final head. Existing application callbacks publish only
the final response; provisional metadata is validated and discarded. A 101
switch, provisional framing fields, H2 provisional END_STREAM and excessive
provisional responses are rejected. H1 EOF after a provisional head is an
incomplete response rather than a pre-response retry opportunity. General
server-side application-generated informational responses and host-specific
capabilities remain separate from this final-only outbound contract.

Native HTTP/1 and HTTP/2 writers expose the optional
``InformationalResponseWriterInterface`` capability for 1xx metadata before
the final response. Status 101 remains owned by protocol upgrade. At most
16 accepted provisional heads are permitted, with the automatic HTTP/1
100 Continue counted through the same writer. Hosted adapters do not
advertise this capability until their real host supports provisional output.

HTTP/1 and HTTP/2 share one strict Expect decision. A single
``100-continue`` field is accepted case-insensitively; unsupported or
ambiguous expectations receive 417 before application dispatch. Native H2
sends 100 on an open request body and skips it for an ended or explicitly
empty body. A rejected expectation retains normal stream flow accounting.

The ``HttpPolicyClient`` uses the same redirect and retry decision owner as
``Http1PolicyClient`` while negotiating the explicitly permitted H1/H2
protocol on every attempt. Redirects consume the intermediate response,
reauthorize the destination and enforce the existing origin/TLS trust
policy. This is a one-shot connection policy runner, not a pool.

The negotiated policy runner optionally accepts ``maxRetryAfterSeconds``
(0–300, disabled by default) for unpublished 429/503 responses on bodyless
GET/HEAD. A single valid delta-seconds or IMF-fixdate value must fit the
configured ceiling and a finite remaining total deadline. The intermediate
body is consumed before a nonblocking retry delay. Cancellation revokes the
wait, and remaining time is checked again before reconnecting. Invalid or
out-of-budget hints leave the original response visible.

Native WebSocket sessions share one one-shot liveness timer. Any valid
inbound frame (including PONG) refreshes the existing idle-activity
contract. Recent activity delays an unnecessary heartbeat ping, while
an idle session is checked no later than its idle deadline subject to
reactor delivery latency. Closing revokes the heartbeat immediately;
the independent close deadline owns the remaining handshake. No mandatory
matched-PONG contract or default timeout change is introduced. If the
backend rejects timer retirement during terminal cleanup, repeat
``WebSocketSession::close()`` after backend recovery to retry retained
handles without delivering a second close notification.

Native WebSocket client and server sessions validate complete fragmented
text messages and close reasons through one UTF-8 rule. Multi-byte code
points may span any fragment boundary; interleaved control frames do not
alter text assembly. Invalid text triggers close 1007 without application
delivery. Protocol failure and close initiation release retained fragment
ownership, and subsequent data frames cannot reach the application.

Verified outbound TLS accepts DNS hostnames (including IDNA A-labels) or
unbracketed IP literals, not wildcard patterns, URI strings or port-bearing
names. Native peer-chain and hostname verification remain mandatory. The
handshake must expose a captured certificate before publishing a verified
connection. Its recorded peer identity cannot be relabeled. Externally
adopted sockets retain their explicit caller-verification contract.

Client DNS identities send the exact DNS name in SNI. IP literals do not
send SNI and still require certificate IP verification. Both TLS roles
validate the same unique ALPN vector and 65,535-byte wire limit; a native
handshake cannot publish an unoffered ALPN value. Explicitly empty server
ALPN cannot be overridden by extra context. No selected ALPN is distinct
from an unapproved HTTP protocol fallback.

Mandatory native mutual TLS requires every supplied CA setting to be
valid, never relying on a conflicting or malformed secondary trust
setting. It forces verified client chains and captured client identity
before server application admission; peer-triggered native crypto warnings
remain within the handshake failure path. TLS 1.3 client-side handshake
completion can precede a server rejection; server admission is the
mutual-authentication boundary. Trusted, missing and independently
untrusted client certificate regressions cover the native policy.

FPM and FrankenPHP native response dispatch share one scoped PHP abort
observation owner. The request context is supplied to the writer, PHP's
ignore-user-abort flag is enabled only while the request runs and restored
in all exits. Observed write/finish aborts cancel the affected request and
allow normal lifecycle finalization. RoadRunner and Swoole-family writers
retain their host write/end failure observation. No claim is made about
immediate detection during unrelated computation or host buffering.

The existing ``RuntimeCapabilities`` snapshot exposes an on-demand
``httpTransport()`` descriptor for streaming, explicit response pressure,
request/response trailers, informational heads and disconnect observation.
Available means the native Runwire transport implements that feature;
host-dependent means actual host behavior must be observed, not inferred
from the edge protocol. All current hosted adapters have buffered request
input; response streaming and disconnect detection are host-dependent.
The existing capability-array schema and runtime ownership remain unchanged.

Optional PSR metadata fidelity
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

PSR-7/17 conversion accepts only known-empty seekable request bodies and
requires the origin-form request target to match the URI path and query.
Conversion never reads arbitrary PSR streams. Header conversion is bounded
at 100 fields and 65,536 bytes; repeated fields are preserved without
appending duplicates to factory-generated headers. PSR-15 middleware
remains host-owned and opt-in, with no mandatory PSR dependency.

Native verified outbound TLS sockets carry the immutable configured trust
fingerprint in addition to the verified peer name. A pool key rejects a
socket with known mismatched TLS provenance, even when encryption and ALPN
agree. Scope, proxy and trust-file revision identities still belong to the
caller; externally adopted transports retain the caller's verification
contract. No passphrase is retained in the provenance fingerprint.

The multiplexed H2 connection exposes its available stream slots before
admission. GOAWAY permanently stops admission, settles refused streams,
and retains accepted responses until the final live stream settles. The
transport then retires rather than remaining an unborrowable socket.
The explicit HTTP session pool owns idle expiry and accepts no new stream
on a draining connection; see :doc:`outbound-handbook-3.0`.

Inbound body dispatch reuses the bounded shared chunk queue. HTTP/1 fixed
and chunked parsing advance directly by the bytes consumed instead of
allocating a continuation for each fragment. HTTP/2 unpadded DATA uses its
existing payload and scalar flow accounting; padded DATA retains explicit
padding validation and receive credit. Neither path changes body or queue
limits. Matched throughput and allocation qualification remain separate.

HTTP/2 graceful drain admission is fenced before GOAWAY is emitted. The
mandatory drain deadline is installed before announcing the boundary, and
failure to install the deadline or admit GOAWAY aborts the transport. Peer
GOAWAY also initiates bounded draining; accepted streams may complete, later
streams are refused, and subsequent error GOAWAY cannot increase the original
accepted stream boundary.
