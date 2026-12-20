HTTP and WebSocket protocols
============================

This guide describes HTTP/1.1, HTTP/2 and WebSocket protocol
contracts, with host requirements and unsupported modes.

Incoming H1 and outgoing H1 wire components
-------------------------------------------

Incoming HTTP/1.1 enforces bounds for request lines, headers, chunks,
body size, parser budgets and connection idle timeout. The
Http1ClientRequestWriter and Http1ClientResponseParser handle
incremental bodies, chunked responses, trailers and malformed
messages. Runwire also provides experimental ``Http1ConnectedExchange`` which streams one request and one response over an already verified established TCP/TLS connection; it offers no DNS dialing, redirecting or active pooling. It releases a fully framed, empty keep-alive socket only after response completion. The experimental ``Http1OutboundClient`` now connects via the shared off-loop DNS and verified Happy Eyeballs dialer, enforcing exact origin TLS identity and HTTP/1.1 ALPN; independent numeric TCP response tests are present. The opt-in ``Http1PolicyClient`` enforces bodyless GET/HEAD redirects, bounded retries, and cross-origin secret stripping. ``BoundedConnectionPool`` supports isolated lease admission and idle reuse but is not automatically wired into the client. The H2 client now has one-shot and live shared-connection paths;
Explicit HttpSessionManager registration provides scoped H1/H2 session pooling and negotiated physical quotas, not automatic cross-origin or proxy coalescing.

.. code-block:: console

   vendor/bin/pest tests/Http1ConnectionTest.php tests/Http1ClientWireTest.php

HTTP/2 server and HPACK
-----------------------

The H2 server has one connection flow-controller and scheduler,
bounded HPACK tables, header blocks, per-stream body queues,
RST_STREAM and GOAWAY. The experimental internal
``Http2ClientHandshake`` validates server SETTINGS, generates an exact
client preface, bounded bodyless HPACK request HEADERS and connection
PING/GOAWAY responses. Independent reference tests now exercise a verified
TLS/ALPN H2 client, concurrent streams, received flow credit, cancellation
and CONTINUATION handling. Native H2 WebSocket extended CONNECT is explicitly opt-in. The new
internal ``Http2ClientSession`` composes bounded single-stream response
HEADERS/CONTINUATION/HPACK and DATA callbacks with control-frame validation
and receive-window credit. The new experimental ``Http2ConnectedExchange``
exclusively owns one externally verified TLS+h2 connection, consumes bounded
response frames and cancels or aborts it on completion (no unsafe pooling).
``Http2OutboundClient`` adds independently verified TLS+h2-only dialing and
a one-shot GET/HEAD exchange; an independent local TLS peer fixture tests
a real certificate/ALPN handshake and frame response. An independent
``HTTP/2 Independent Reference`` workflow now validates this outbound client
against upstream Python ``hyper-h2`` under pinned 8.4/8.5 PHP matrices,
including verified CA/SAN/TLS, ALPN, HPACK HEADERS and streamed body.
The single-request H2 client deliberately does not multiplex, while the
separate verified shared-session transport does. H2 server push, extended
CONNECT remain outside these client contracts.
An independent negotiated H1/H2 client supports **explicit** TLS fallback.

.. code-block:: console

   vendor/bin/pest tests/Http2ConnectionTest.php tests/Http2AbuseTest.php
   vendor/bin/pest tests/Http2ClientHandshakeTest.php tests/Http2ClientResponseParserTest.php
   vendor/bin/pest tests/Http2ClientSessionTest.php tests/Http2ConnectedExchangeTest.php
   vendor/bin/pest tests/Http2OutboundClientTest.php tests/Http2ConnectedExchangeCancellationTest.php
   vendor/bin/pest --configuration=pest.xml qa/reference/Http2IndependentReferenceTest.php

Native HTTP/3 and QUIC
----------------------

Removed in 4.0. Terminate public HTTP/3 at a dedicated edge; forward
HTTP/1.1 or HTTP/2 to Runwire. There is no WebTransport implementation.

WebSocket status
----------------

Deferred inbound WebSocket dispatch is owned by the session. Terminal
closure revokes application callbacks and buffered messages even if a
native one-shot rejects cancellation. A late delivery cannot retain or
reactivate the closed session; explicit repeated close retries the
retained registration while the owner is still available. Application
callback failures retain the existing sanitized 1011 close policy;
deferred reactor failures preserve the initiating exception through cleanup. Independent peer churn remains a
release qualification requirement.


Inbound HTTP/1.1 WebSocket upgrade validates request headers, masking,
bounded fragmentation, UTF-8, ping/pong, close and session ownership.
Runwire 4.2 supports outbound HTTP/1.1
``WebSocketClient::connect()`` for ws/wss over the verified nonblocking
Happy Eyeballs dialer. It validates an HTTP/1.1 101 response and
subprotocol, preserves coalesced frames, and uses the same WebSocket
session lifecycle with client masking. Independent TCP and verified TLS
peers exercise both roles, repeated fragmented messages, ping/pong, clean
close and stalled-reader sibling progress. Supported operation depends on
the configured runtime and TLS policy. Sustained release performance
certification is separate. Bounded no-context-takeover per-message deflate is
opt-in. An inbound native HTTP/2 server may opt in to RFC 8441 through
``Http2Limits::withWebSocketConnect()`` and the same application-level
``WebSocketUpgrade::accept()`` call. The server advertises SETTINGS 0x8,
validates extended CONNECT metadata and returns status 200, not 101.
The session owns only its H2 stream, including DATA queues, receive credit,
RST_STREAM, close and graceful drain. Other streams share the connection
and remain independently schedulable. Browser Origin and subprotocol
policies are unchanged. The outbound Runwire WebSocket client continues to
use explicit H1 ws/wss; server support is independently exercised by
hyper-h2 and websockets.
For excluded protocols and retired protocol scope, see the limitations
in :doc:`features`.

.. code-block:: console

   vendor/bin/pest tests/WebSocketIntegrationTest.php tests/WebSocketFrameParserTest.php
   vendor/bin/pest tests/WebSocketOutboundClientTest.php tests/WebSocketOutboundTlsTest.php
   vendor/bin/pest tests/WebSocketConcurrentSessionsTest.php tests/WebSocketBackpressureAcceptanceTest.php
   vendor/bin/pest tests/WebSocketDeterministicFuzzTest.php

Budgets, cancellation and safety
--------------------------------

One established connection has one active read/cancellation owner.
Enforce headers, HPACK, body and write-queue
budgets. Session-fatal protocol violations terminate the session;
stream-local errors must not corrupt siblings. Never silently
replay unsafe methods or forward credentials across origins.

HTTP/2 client stream-state groundwork
-------------------------------------

The internal H2 response decoder accepts validated odd client stream IDs
with bounded header/body memory and isolated terminal state. The distinct
multiplexed protocol and transport owners are implemented and exercised
against a real external TLS/hyper-h2 peer; existing one-shot clients remain
one-shot. Independent tests cover concurrent scheduling, GOAWAY, RST_STREAM
and outbound WINDOW_UPDATE credit. The internal
``Http2ClientMultiplexSession`` is a protocol-only preparation: it accepts
bounded concurrent same-origin GET/HEAD streams, reuses one HPACK decoder,
prevents cross-stream CONTINUATION interleaving and isolates client CANCEL,
peer RST and GOAWAY. **It does not itself own a socket, TLS identity, deadline, write budget
or event loop.** The separate Http2MultiplexConnection supplies that
callback/transport integration. Explicit scoped HTTP session pooling uses the managed connection owner; arbitrary cross-origin or proxy reuse remains outside the contract. Independent protocol and release-performance gates remain distinct.

.. code-block:: console

   vendor/bin/pest tests/Http2ClientMultiplexSessionTest.php


Live HTTP/2 multiplexer transport groundwork
--------------------------------------------

The experimental ``Http2MultiplexConnection`` now binds the connection-scoped
protocol session to one caller-supplied, separately verified TLS+ALPN ``h2``
stream. Its callbacks admit simultaneous same-origin bodyless requests after
server SETTINGS, isolate stream cancellation and response completion, and
cap outgoing control buffers, deadlines and active slots. A live socket-pair
fixture verifies sibling H2 exchanges and client RST handling without
pretending the fixture performs TLS verification. The independent
``hyper-h2`` TLS suite separately verifies the real shared-connection
multiplexer with reversed responses, large flow windows, authenticated
cancellation and slow sibling completion. HTTP/2 interoperability tests
is covered; explicit scoped session pooling and release performance
certification have their own verification gates. The specified API and protocol limits apply.

.. code-block:: console

   vendor/bin/pest tests/Http2MultiplexConnectionTest.php

Independent concurrent TLS HTTP/2 interoperability
--------------------------------------------------

A separate, mandatory ``HTTP/2 Independent Reference`` PR workflow executes
``qa/reference/Http2MultiplexIndependentReferenceTest.php`` on PHP 8.4 and 8.5
against upstream ``hyper-h2``. The peer verifies one real TLS/ALPN socket,
two concurrent request streams and reversed responses with connection-
scoped HPACK. Independent reference and PHPForge source suites
passed on PHP 8.4/8.5; real canceled streams, bounded 64-cycle churn,
slow peers and saturated flow windows are also covered. Full frozen-release
fault and resource certification remain U15/U17 responsibilities.


HTTP/2 receive-window stress and canceled streams
-------------------------------------------------

The same mandatory independent TLS/hyper-h2 reference now has an additional
flow-pressure mode: each of two simultaneously live streams carries 131072
bytes, deliberately exceeding the default 65535-byte connection and stream
receive windows. Peer completion therefore tests credit replenishment and
sibling fairness rather than merely testing short responses. A separate
64-generation protocol regression exercises stream-local RST, pending peer
acknowledgments, exactly-once completion and the fixed retired-stream budget.
These development tests satisfy the development flow/cancel acceptance,
not production benchmarking, full release certification.


Explicit outbound H1/H2 ALPN selection
--------------------------------------

The experimental ``HttpNegotiatingOutboundClient`` uses one existing outbound
verified TLS connection and selects an H1 or H2 exchange only after actual
ALPN negotiation. It advertises only the caller-approved HTTP/1.1/H2 versions,
preserves the original certificate peer identity, and requires explicit
fallback permission before H2 can become HTTP/1.1. Unsupported ALPN identifiers, including h3, are deliberately rejected rather than downgraded. Plain HTTP remains a separate, explicit H1-only opt-in. Independent
TLS reference fixtures offer H2 and H1 individually to exercise selection,
not mock negotiation. Exact-source negotiated TLS H1/H2 QA is accepted.

The independent TLS reference also probes a strict H2 client against a
peer advertising only HTTP/1.1: no HTTP request may be emitted during a
forbidden ALPN downgrade. This is separate from the explicitly permitted H1
fallback case; both are mandatory CI cases before enabling this protocol mode.


Authenticated HTTP/2 stream cancellation interoperability
---------------------------------------------------------

The mandatory independent ``hyper-h2`` TLS workflow additionally checks a
live pair of accepted requests where Runwire cancels stream one with
``RST_STREAM`` and completes stream three over the same verified connection.
This supplements deterministic 64-generation cancellation tests and the
large-body flow-window workload. Exact-head full quality and sustained
This real TLS acceptance is bounded to the verified client scenario; release soak is separate.


Independent stalled-sibling HTTP/2 acceptance
---------------------------------------------

The TLS reference server can now withhold completion of one H2 response while
completing the other over the same verified connection, then finish the
initially stalled stream. This mode is mandatory beside the independent
out-of-order response, 131072-byte flow-window, and authenticated RST modes.
It tests stream-local fairness and cancellation, not the final multi-hour
release performance and leak certification. A new exact-source QA run is
required to validate protocol security beyond basic interoperability.

Native request upload deadline
------------------------------

When ``RequestExecutionPolicy::maxExecutionSeconds`` is configured, the native
HTTP/1 and HTTP/2 request body also has an absolute upload ceiling beginning at
validated header admission. Body progress cannot renew this ceiling. HTTP/1
uses its existing 408 failure path and HTTP/2 cancels only the affected stream;
other HTTP/2 streams retain their own independent lifetimes. The ceiling is
retired at the end of the request upload and does not constrain a subsequent
response. With the default null setting the existing idle/size protections
remain unchanged. Host-owned ingress deadlines remain the host's responsibility.


Policy-driven HTTP content coding
---------------------------------

``HttpCompressedResponse::send()`` uses an explicit ``HttpCompressionPolicy``
to negotiate eligible responses with a known decoded length. A client
uses ``ClientRequest::withAcceptedCompression()`` to advertise decoders
available to ``ClientDecodedResponse``. It can also explicitly encode an
eligible uncoded upload through ``ClientRequest::withCompressedUpload()``.

Gzip requires zlib. Brotli and Zstandard encoders require the corresponding
bounded streaming API from ``runwire_native`` or the suggested PHP extension.
Bounded generic Brotli and Zstandard decoding requires the corresponding
``runwire_native`` codec capability. Among equally weighted, mutually
supported codings, selection prefers Zstandard, Brotli, then gzip.
Response eligibility, identity handling, wire and decoded length limits,
and codec admission apply regardless of the selected coding.

Explicit outbound gzip streaming
--------------------------------

Call ``ClientRequest::withGzipBody()`` for a single-use, uncoded streaming
upload. Runwire adds the content coding without guessing an encoded length.
The source's readiness notification and terminal trailers are retained; a
cancelled encoder is retired rather than replayed. Existing manually coded
body sources are unchanged. The optional native zlib extension is required.

For a response, construct ``ClientGzipResponse`` with the request and the
header, body and trailer callbacks, then pass its ``headers`` callable and
``observer()`` to the existing outbound client. Explicitly set the request's
Accept-Encoding header if negotiation is desired. The adapter accepts gzip
or identity and preserves the original wire header fields (including encoded
Content-Length). Decoded bytes are subject to configured total and per-turn
limits, and bounded native input slices limit transient expansion. Gzip member
integrity, including concatenated members, is verified before successful
terminal completion; a corrupt or incomplete member fails the exchange.
Streaming consumers must not treat an incomplete result as committed data.
HTTP/1.1 and HTTP/2 framing, redirect and retry policy remain transport-owned.
Independent sustained compression qualification remains a release gate.
