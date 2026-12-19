# Runwire 5.0 native capability contracts

## P05-01 Explicit HTTP/2 WebSocket transport

Use the existing native H2 stream owners for extended CONNECT. The server advertises `SETTINGS_ENABLE_CONNECT_PROTOCOL=1` only when its H2 listener is explicitly configured for WebSocket upgrades. The application checks the endpoint and its authorization before calling `WebSocketUpgrade::accept()`. Ordinary CONNECT and the existing H1 upgrade retain their own entry points.

An outbound WebSocket opens one extended CONNECT stream on a caller-owned, verified TLS connection that negotiated `h2`. The client may send the stream only after the peer advertises support. The setting accepts 0 or 1, and a peer that enables the capability cannot revoke it on that connection. The stream uses the verified HTTPS authority and exact request path, with `:method=CONNECT`, `:protocol=websocket`, `:scheme=https` and WebSocket negotiation headers. The request omits H1 connection headers and handshake proof fields. The Runwire endpoint expects HTTP 200 and validates the selected subprotocol and extension before publishing a session. [RFC 8441](https://www.rfc-editor.org/rfc/rfc8441.html#section-3)

Reuse `Http2MultiplexConnection` for same-origin checks, trusted dial identity, HPACK, stream admission, deadlines and cancellation. The session attaches one protocol owner to the admitted stream. WebSocket framing keeps client masking and the existing negotiated compression profile. HTTP/2 owns DATA windows, send pressure, END_STREAM, reset and GOAWAY. A terminal tunnel releases its stream permit and leaves sibling traffic under the connection owner. The existing H1 client remains the explicit choice for an H1 peer. Selecting H2 does not issue a second connection or replay credentials across transports.

The advertised inbound implementation is a native listener capability. Hosted writers continue to reject native stream upgrade. The outbound API uses the supplied H2 owner, so it inherits that owner's origin partition and lifetime. Managed or pooled use requires the same verified partition and a stream lease that lives until the tunnel retires. Keep automatic selection and default promotion behind the peer, load and resource evidence.

## P05-02 Native listener configuration

Set the `Server` named argument `http2: (new Http2Limits())->withWebSocketConnect()` for a native TLS listener whose ALPN policy offers `h2`. The native connection owner retains the configured stream, header and byte ceilings. In the handler, check the target, origin and application authorization before accepting the requested subprotocol. The native writer returns status 200 on its owning stream and retains normal HTTP/2 framing for sibling exchanges. The default limits leave the capability disabled.

The native tests exercise advertisement, malformed or ordinary CONNECT handling, accepted DATA, sibling response isolation and authorized shutdown. The independent TLS peer exercises the same listener setting and verifies plain and negotiated-deflate tunnels on the pushed batch. [Hosted reference](https://github.com/infocyph/Runwire/actions/runs/50478843600)

## P06-01 and P06-02 Resolver selection

Select the DNS resolver at worker or host-instance setup. A caller-supplied resolver takes precedence. An extension-backed Swoole loop in a live host coroutine may prefer native DNS once it resolves the installed host API. Outside that context use the caller's bounded ProcessExecutor. An explicitly required native backend uses the direct Swoole resolver constructor and reports missing support. The preferred backend does not change after setup or retry on a different backend.

Native lookup treats the caller deadline and operation retirement separately. A canceled caller settles immediately, while the pending slot remains owned until both native A and AAAA operations finish. Each resolver owns its admission and each cache owns its TTL, waiter and eviction limits. The dialer still validates numeric candidates and verifies the connected peer against destination policy before publishing it. TLS continues to use the original name and port.

## P07 Inherited listener manifests

Call the optional Linux NTS CLI activation API with an exact ordered manifest before workers or unrelated exec owners exist. The native entry point checks PID, count, descriptors, endpoint identity, transport and listening state before adoption. PHP transfers each stream once to a direct or runtime-managed listener. Native duplicates are close-on-exec, and only the owning listener retires a transferred stream. The service manager retains the bind and any filesystem Unix path.

Explicit inherited TLS uses a `tls://` TCP manifest and the same accepted-connection TLS configuration used by a direct listener. The independent kernel fixture exercises explicit cleartext, TLS, ALPN and prefork paths. Aggregate diagnostics report only owner affinity and unclaimed, transferred and retired counts. The real prefork fixture rotates workers after their request budget, reloads the supervisor with SIGHUP, replaces a confirmed child after unexpected exit and exercises all inherited protocols through retirement. An independent sustained workload remains part of the promotion gate.

## P08 Native terminal ownership

Use `ProcessRunner::startTerminal()` with explicit `TerminalOptions` for a controlling terminal, a trusted absolute helper and a command subject to ProcessPolicy. The native launcher exposes merged stdout and stderr and retains terminal line discipline. Closing the input source ends that producer. Terminal EOF is a terminal control operation. Resize acts on the owned PTY while the direct child is live. Terminal allocation, close-on-exec isolation and process-group establishment precede publishing readiness.

The startup pipe reports terminal establishment and closes on exec. The helper retries interrupted marker writes and fails closed if readiness cannot be sent. The real terminal peer checks initial size, resize, interactive input, interrupt handling, output bounds, startup failure, timeout, token cancellation and repeated retirement. Ordinary process modes continue through their existing launch paths.

## P05-03 through P05-08 Outbound extended CONNECT

The caller opens an explicit CONNECT on its verified TLS+h2 multiplex owner. Peer SETTINGS and stream admission are checked before encoding. The CONNECT handshake validates the status and selected negotiation and retires its handshake deadline before exposing the shared WebSocket session in client mode. The cancellation subscription lives through tunnel retirement.

The tunnel consumes its own H2 stream credit as it reads. Its bounded upload producer yields to the existing fair DATA scheduler and queues final END_STREAM behind pending frames. A peer reset or local cancellation releases this stream's upload and receive owners. The final write drains on GOAWAY for already accepted streams. Local tests cover refusal and denial, partial inbound DATA, policy and simultaneous HTTP. Independent peers exercise real TLS, H2, subprotocol negotiation, plain messages and negotiated deflate in both transport roles. Hosted and load gates remain separate.
