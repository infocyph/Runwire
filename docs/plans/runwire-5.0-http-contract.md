# Runwire 5.0 HTTP body and ownership design

This design covers the first local 5.0 batch. The [baseline inventory](runwire-5.0-baseline-inventory.md) identifies current entry points, and the [evidence ledger](runwire-5.0-evidence-ledger.md) names the applicable qualification. Existing API signatures and defaults remain compatible in this batch.

## P01-01 primary streaming contract

Use `RequestBodyInterface` for received representation bytes. Native handlers get it from `HttpRequest::body`, and outbound pull consumers get it from `ClientExchangeInterface::send()` and `ClientResponseInterface::body()`. Both paths already use the bounded `StreamingRequestBody` implementation where the transport can deliver incrementally. Hosted adapters may supply `BufferedRequestBody` under the same read contract. Keep protocol parsing, replay and transmission ownership with the native or hosted adapter.

| Operation | Contract |
| --- | --- |
| `read($maxBytes)` | Read up to the requested number of available bytes. An empty read can mean temporary starvation. Readiness and end observers are used instead of polling. One consumer owns reads and its registrations. |
| `onData()` and `onEnd()` | Callbacks are reactor-local readiness signals and can run immediately at registration or while a transport callback is active. They must return promptly. An end notification can arrive before the last buffered bytes have been consumed. |
| EOF, failure and trailers | `eof()` reports drained completion. Outbound bodies can return validated buffered bytes before throwing a terminal transport error. Trailers become visible only after successful framing and, for decoded bodies, validated codec settlement. A failed transfer does not publish its trailers. |
| Backpressure | Native H1 stops reading at its configured high watermark and resumes at relief. H2 uses stream credit from actual reads and validated padding while maintaining independent connection credit. The owner charges wire bytes to the wire budget and decoded bytes to the decoded budget before delivery. Hosted body and writer capabilities control what pressure can be observed. |
| Cancellation | The inbound request owns its `RequestContext`. The outbound coroutine scope and explicit `ClientResponseInterface::close()` own the pull exchange. Cancellation wakes or detaches waiters through those owners and releases the corresponding body/stream. A shared H2 connection remains live while it has other valid streams. |
| Producer and sink | Keep `ClientBodySourceInterface` for uploads and its optional `ClientBodyReadyInterface` for detachable wakeups. Keep `ResponseWriterInterface` for server writes and terminal/drain signals. Transformations fit at the byte boundary without changing either transport’s terminal owner. |

Keep immediate callback consumption as a supported outbound interface. An immediate consumer can accept the validated slice directly, while deferred consumption uses the bounded pull body. Both paths must retain the existing final-header, framing and settlement rules. The presence of a callback must never widen a queue, suspend a reactor or change the scoped failure behavior.

## P01-02 Selection and capability semantics

Use `RuntimeSelector` and `RuntimeCapabilities` to select the driver and report host ownership. Use `HttpTransportCapabilities` to describe native and host-dependent HTTP features. Keep capability decisions at the narrowest scope with sufficient facts.

| Scope | Verified facts and resulting contract |
| --- | --- |
| Build and runtime startup | PHP and SAPI, optional extension availability and callable native APIs, selected driver and actual loop owner. `Runtime::selection()` identifies the accepted driver. Host adapters can expose request capabilities through the existing runtime context without starting a worker or reactor. |
| Listener or route registration | The validated operator policy fixes bounds, permitted protocol variants and explicitly required capabilities. A required unavailable capability fails at the selecting owner. Disabled configuration continues through the ordinary path. |
| Connection or upgrade | Verified TLS/ALPN, H2 settings, peer extension offer or acceptance and endpoint policy determine active capabilities. A runtime snapshot records known support and cannot report that an individual peer negotiated it. |
| Request, exchange or message | Active owner, cancellation and deadline, role, metadata, current admission and caller authorization determine operation eligibility. A codec grant belongs to the current representation or message. Keep portable or raw fallback only when compatible with the caller’s intent. |

Existing selector tests cover resolved driver snapshots and required OPcache failure. `HostOwnedWorkTest` covers caller-provided runtime ownership. Zlib-dependent paths are separately covered under P03 and P04 with present and absent qualification.

## P01-03 Public API dispositions

| Published 4.2 surface | Batch disposition |
| --- | --- |
| `RequestBodyInterface`, `HttpRequest::body`, `ClientExchangeInterface`, `ClientResponseInterface` and `ClientPullExchange` | Retain all names, constructor arguments, defaults and independently owned close behavior. Use the reader and exchange as the primary streamed input and pull-response interfaces. |
| `ResponseWriterInterface`, `InformationalResponseWriterInterface`, `ResponseTransfer` and concrete native and host writers | Retain existing signatures and writer-specific capability reporting. New transfers or policies are explicit and reuse the existing writer boundary. |
| `HttpOutboundDispatcher`, pooled and managed dispatchers, direct exchange clients, and `ClientResponseBodyObserver` | Retain callback paths for existing consumers, including direct application delivery where bounded by the transport. A callback is never silently converted into a buffered representation. |
| `ClientRequest`, existing gzip upload/observer entry points and body source/readiness interfaces | Retain caller-owned negotiation, single-use producers, validated trailers and raw representation by default. New policy entry points use explicit parameters or additive methods. |
| `WebSocketOptions`, `WebSocketClient`, `WebSocketUpgrade` and `WebSocketSession` | Retain constructor and extension negotiation signatures and ordinary, fragment and explicit compressed sends. Additional eligibility APIs require the caller to authorize compression of that message. |

The local batch does not need a breaking declaration or default delta. Reproduce the comparisons with the 4.2 manifest and test both old and new paths. Removal of any 4.2 surface requires a separate explicit decision, migration example and reviewed declaration delta.

## P01-04 Resource ownership and terminal state

| Resource | Owner and lifecycle |
| --- | --- |
| Inbound body, response and request scope | Parser and concrete writer own protocol state. The request context carries cancellation and deadline. Stream completion publishes validated trailers once, and cleanup discards unread payload within the original bounds. Transfer helpers own only their attached byte pump and release it on terminal or cancellation. |
| Outbound upload readiness | An exchange or specific multiplexed stream owns `ClientUploadWakeup`. Register before exposing a transport callback. Revoke callback authority before unsubscribe, so reentrant or late delivery does not revive a retired body. |
| Outbound receive body and H2 credit | `ClientPullResponse` owns the application read and close boundary; `ClientReceiveFlow` holds the bounded buffer and authorized stream credit. The peer frame parser owns frame and connection credit. On terminal, retire protocol callbacks before delivering failure or EOF. |
| Pooled connection and stream permits | The physical session belongs to its pool route/tenant/origin scope. Individual stream ownership is bounded per session. A failed release remains charged until retirement can be proven. |
| Timers, tasks and byte queues | Reactor timers are retired by their registering scope or supervisor. Release reservations only when the underlying queue, callback or operation has settled. Reentrancy cannot transfer a previously revoked registration. |
| Processes and native handles | The process runner owns subprocess I/O and reaping, the supervisor owns worker slots, and explicit activation/terminal entry points own descriptors until one validated transfer. Hosted runtimes retain ownership of their workers and reactors. |

For terminal observers, publish the terminal state before invoking callbacks and preserve the first causal failure. Repeated cleanup releases only resources still owned by the caller. Callbacks must not allow sibling operations to settle or free detached stream capacity.

## P01-05 Admission and resource budgets

Preserve the 4.2 defaults and hard limits until workload evidence supports an explicit change.

| Boundary | Budget and settlement evidence |
| --- | --- |
| Native H1 ingress | `Http1Limits` bounds the default 16 MiB cumulative body and 1 MiB pending buffer. 256 KiB and 512 KiB are the pause/resume window boundaries. Preserve the 256 parser steps per tick and configured idle and header deadlines. |
| Native H2 ingress and response | `Http2Limits` defaults to 65,535 pending body bytes per stream, 100 concurrent streams, 1 MiB pending response per stream, 8 MiB aggregate pending responses and 1 MiB wire queue. Flow windows account for entire DATA frames including padding. Returning local credit does not manufacture connection credit. |
| Client pull and queue accounting | Keep 65,535 bytes per pull response and the existing low/high watermarks. Shared worker `ByteBudget` and connection limits remain authoritative where the current owner attaches them. Reject oversized values before allocation and preserve exact-accounting transfers within one budget. |
| Codecs | Bound decoded and wire bytes separately, keep native input slices small, reuse existing context charges and reserve before activation. Newly opted-in policies must also bound expansion and cumulative work. Exhaustion terminates or declines only the scoped feature according to its explicit policy. |
| Timers, file descriptors and processes | Use the existing deadlines, descriptor and session quotas and supervisor admission. Every new async waiter has at most one live reservation, with release or retryable retention shown under cancellation and startup failure. |

Keep configurations finite, positive where required and internally ordered. Exercise zero, invalid and saturation inputs through the body/profile and resource admission tests rather than weakening bounds to admit a test case.

## P01-06 Policy, negotiation and trust boundaries

Immutable operator configuration defines allowed modes, exact limits and host ownership. The caller deliberately selects a per-exchange policy within those bounds. Authorization and destination validation happen before send, including each redirected location. New policies only act on a validated response or upgrade after the peer’s supported mode is known.

For HTTP, preserve representation bytes by default. Compressed delivery requires a route or client policy that opts in, plus compatible request/response metadata. Treat representation-dependent headers as part of the transform. Default to identity for content where eligibility is unknown, and fail if the peer rejects all safe representations. For WebSocket compression, preserve the negotiated no-context-takeover profile and require an explicit eligible-message decision before automatic encoding. A session-wide negotiation grant allows decoding but does not authorize sending secret material.

Enabled, required and raw/disabled choices remain distinct. Unsupported explicitly required behavior produces a scoped error. A fallback must preserve authorization, policy, transport and resource contracts. Per-request or per-peer checks remain active even if runtime capabilities were verified at startup.

Protocol references [HTTP content coding negotiation](https://www.rfc-editor.org/rfc/rfc9110.html#section-12.5.3) and [WebSocket no-context-takeover](https://www.rfc-editor.org/rfc/rfc7692.html#section-7.1.1).

## P01-07 Shared transfer retirement

`ResponseTransfer::stream()` lazily attaches one drain waiter on the first pressured write. It uses the existing terminal observer contract shared by native H1 and H2 writers. A terminal writer wakes the pending transfer even when the transport can no longer drain. The coroutine surfaces cancellation or terminal failure and releases its source. Each drain registration retains its own completion signal, so a late drain cannot resolve a subsequent wait. The unpressured transfer path does not allocate a waiter.

## P01-08 Compatibility checkpoint

The first batch retains 4.2 public declarations and defaults. The new surfaces are additive and explicitly invoked. The read contract and client body adapter bridge incoming bodies to H1 and H2 uploads. HTTP compression remains an explicit policy at the authorized representation boundary. WebSocket compression uses the accepted no-context-takeover profile with an explicit eligibility choice for each message. Existing raw, explicit and callback operations remain supported.

The 4.2 declaration gate continues to reject unapproved deltas. Recheck the exact batch with the public API, package, analyzer and hosted protocol gates. A default change, removal or incompatible protocol behavior remains gated on maintainer approval and migration evidence. The deferred A/A and promotion checks still apply.

## P02-01 Shared body upload

`ClientStreamingBody` exposes an already owned `RequestBodyInterface` as one outbound `ClientBodyReadyInterface`. The adapter uses the existing read and terminal notifications and allocates no second payload queue. Its one subscription releases its transport callback on unsubscription or failed notification setup. The source publishes trailers after successful EOF. The caller supplies the existing request cancellation and deadline when bridging an inbound request. A received body is single-use and follows the existing streaming upload replay rules.

## P02-02 Native H1 ingress

The native H1 parser already drives the shared `RequestBodyInterface`. Framing admission precedes `100 Continue`, queue limits pause and resume parsing, and early completion drains or closes the original request before pipeline reuse. Keep this path and its scheduling and worker-byte limits. The focused native H1 suites cover fragmented headers, fixed-length and chunked bodies, premature close, and pipelined messages.

## P02-03 Native H1 outbound streaming

The H1 connected client accepts `ClientStreamingBody` via the existing producer readiness and framing state machine. The new socket case holds the producer empty, publishes data and EOF through the shared body, then checks response completion, pooled idle safety and retirement of watchers and timers. Manual resume and native readiness regression cases remain in the same fixture.

## P02-04 Native H2 ingress

Native H2 request bodies already use the shared read contract. The stream owns application demand and the frame parser accounts for wire credit, including padding. Existing tests cover independent siblings, response budget scheduling, early expectations, peer GOAWAY and larger configured receive windows. The shared adapter needs no H2 ingress allocation or framing path.

## P02-05 Native H2 outbound streaming

Connected H2 uploads exercise the same shared producer across starvation, readiness, DATA delivery and EOF. Existing multiplexed tests cover credit ownership, simultaneous uploads, cancellation, trailer commitment and isolation of reentrant producer errors. The pooled and direct clients continue to use the transport-owned `ClientUploadWakeup` boundary.

## P02-06 Hosted body ownership

Host adapters expose the same buffered body or writer boundary permitted by the host. FPM, FrankenPHP, RoadRunner and Swoole-family paths preserve host worker ownership, request finalization, raw header handling and scoped rejection. Runwire does not infer asynchronous streaming or disconnect observation from host readiness. Host callbacks and persistent request resets stay with each adapter.

## P02-07 Scoped body transfer settlement

`ResponseTransfer::body()` moves bounded slices from a borrowed HTTP body into the existing writer. One scoped reader waits for data or EOF and wakes when the writer or native source retires. Writer terminal and drainage waiters are attached only as needed, and weak callbacks retain no retired coroutine. The existing request cancellation stays authoritative. The reader rechecks cancellation and terminal state after native read callbacks before handing a slice to any consumer. The caller retains the source and reads validated trailers after the transfer.

## P02-08 Metadata and retry ownership

Shared outbound bodies are single-use producers and do not acquire replayability. The connected and pooled transports still decide framing and normalize response metadata. Outbound URI approval survives request enrichment and each redirect is authorized independently. Pull consumption preserves raw bytes and exposes trailers at successful completion. The existing retry, early-final and status-driven suppression rules remain at the transport boundaries.

## P02-09 Shared flow pressure limits

The adapters use the existing byte queues, low and high watermarks, per-peer credit, worker budgets and scheduler limits. They add no payload queue. Receive readiness sleeps until notification, transfer waits for observed write relief, and interruption wakes only the associated transfer. The existing optional diagnostics provide queue and retirement evidence without enabling a new default metrics path.

## P03-01 Explicit HTTP codec policy

`HttpCompressionPolicy` establishes per-route or per-client wire, decoded, expansion and per-turn limits. Choose a policy explicitly for each direction where the application can authorize the transform. The default HTTP and raw body APIs keep representation bytes. Optional capability can be checked at startup, and an explicitly required gzip operation raises a scoped capability error when its functions are unavailable.

## P03-02 Bounded HTTP coding negotiation

The policy resolves Zstandard, Brotli, gzip or identity with bounded field and member counts, strict weights, wildcard precedence and per-representation eligibility. Client quality takes precedence. The default server preference for equal weights is Zstandard, Brotli, then gzip among installed encoder capabilities. Conflicting duplicates and unsupported receive codings fail at the explicit coding boundary. When the peer refuses both permitted representations, selection returns no representation for the writer to settle.

## P03-03 Authorized request decoding

Call `HttpCompressedRequest::consume()` after authenticating and authorizing the endpoint and selecting its limits. It uses the scoped body reader and releases a reservation per native decoder. Wire bytes, decoded bytes, expansion ratio, native work per slice, per-turn output and member count are bounded. Commit any application effects only after complete member integrity and trailer validation. The existing client callback decoder shares the native decoder while retaining its 4.2 entry point and limits.

## P03-04 Policy-selected response encoding

`HttpCompressedResponse::send()` negotiates before starting a writer, then uses bounded slices, writer pressure and scoped cancellation. Identity preserves representation headers. A selected content coding uses transport framing for the encoded bytes and supplies the relevant `Vary` field. No safe representation yields 406. Bodyless, pre-coded, opaque, ranged and validator-bound representations retain their original representation. The helper requires a writer without response trailer emission because that is the current common writer contract.

## P03-05 Single-use client gzip upload

`ClientRequest::withCompressedUpload()` opts an eligible single-use source into the selected encoder. Choose the upload coding using the destination’s known capabilities. A length hint is needed when the policy has a positive minimum. Explicit coding, length, ranges or representation integrity fields leave ownership with the caller. The transport controls readiness and retirement. An upload enforces both input and wire limits, releases native capacity on completion or failure, and delivers source trailers after encoded EOF.

## P03-06 Bounded gzip download and wire metadata

`ClientRequest::withAcceptedCompression()` preserves a caller-supplied preference. `ClientDecodedResponse` selects the authorized coding once, consumes the existing pull body inside its scope and exposes validated wire headers on demand. Its decoded metadata omits representation coding, length, ranges and integrity fields when a coded body is transformed. Bodyless responses keep the wire metadata. A partial or unrequested compressed response fails selection, with the caller still owning the original response until selection succeeds.

## P03-07 Compression eligibility boundary

Keep the default identity response unless the route explicitly classifies the complete representation as eligible. A route must decline compression whenever a message may combine sensitive data with request-controlled content, even if its headers appear eligible. The response path also declines transformation for authentication, cookies, private or no-transform cache controls, ranges, representation validators and opaque formats. Long-lived processes should reuse the policy per applicable owner so codec reservations bound concurrent work. The selectable codings are `zstd`, `br` and `gzip`, with identity as the uncompressed mode. The raw HTTP path can also pass through caller-managed representations.

## P03-08 Optional codec capability and cleanup

A subprocess disables the required inflate function and verifies identity, no common representation and explicit required-capability failure. A scoped cancellation during a partial member releases codec capacity and permits a subsequent request. Existing tests cover invalid native input, rejected writer framing and wire limits. No process-global codec or default negotiation is needed.

## P04-01 WebSocket message policy

Retain the explicitly offered RFC 7692 profile requiring both endpoints to reset their dictionaries after each message. An accepted session can decode messages from its peer, and compression of each complete outgoing message needs an application eligibility decision. Small, non-beneficial and caller-selected raw messages use ordinary frames. Existing raw, forced and incremental sends remain valid entry points.

## P04-02 Shared WebSocket offer and acceptance

Native H1 and H2 server upgrades share `WebSocketUpgrade` and `WebSocketDeflate::offered()`. The outbound H1 handshake applies the same exact profile parser when verifying the selected extension. The existing path refuses unsolicited or incompatible selections and keeps subprotocol, origin, TLS and destination checks at upgrade. An extension-free peer keeps the plain session.

## P04-03 Explicitly eligible complete message sends

Use `WebSocketSession::sendMessage($message, compressionEligible: true)` only for an eligible complete message. The raw path applies to small or non-beneficial messages and peers that declined the extension. Payload type and UTF-8 checking, client masking, RSV1 signaling, and unfinished-fragment protection stay with the existing session. Forced compression and incremental frame methods remain available.

## P04-04 Bounded per-message decode

The existing receiver decodes small native input slices and limits encoded and decoded message sizes separately. Continuations reuse only the current message decoder. The parser forbids RSV1 on continuations or control frames, preserves control delivery interleaved with data and validates decoded UTF-8 before application delivery. Closing or resetting a stream clears its fragmented-message state and codec reservation.

## P04-05 Outbound codec workspace and fairness

The opportunistic send uses a bounded input range capped by both its 64 KiB ceiling and the session read-turn budget. On a worker-owned transport, both explicit and opportunistic compression reserve conservative native and frame workspace before encoding and release it after the synchronous write. The opportunistic path can use the normal raw write under workspace pressure. A forced write reports limit rejection. The underlying transport retains queue accounting and on-drain scheduling.

## P04-06 WebSocket compression eligibility

Leave the session option disabled when the application cannot classify the traffic. With negotiation enabled, leave message eligibility false for any message whose secret-bearing content could interact with peer-controlled content. Force-compression APIs also require that application decision. The current profile requires fresh native state for every new message. Decoder size and native budgets remain enforced during churn and rejection.

## P04-07 Independent WebSocket peer coverage

The pinned independent Python peer exercises opportunistic output on both ws and wss client/server modes. The TLS extended CONNECT peer keeps its plain stream pressure and sibling isolation tests and also negotiates deflate on a second stream, verifies compressed delivery through its own codec and resets the tunnel. Hosted HTTP writers that lack native upgrade keep their explicit rejection path. A local subprocess with a required zlib function disabled confirmed plain options and explicit opt-in failure.

## P03 Optional codec deployment

Install the separate Zstandard or Brotli PHP extension to enable its incremental encoder. Composer lists both as optional suggestions. Gzip uses zlib. For bounded Brotli and Zstandard decoding, enable either codec on the optional Runwire native extension with `--with-runwire-brotli` or `--with-runwire-zstd` alongside `--enable-runwire-native`. The linked native builds also provide encoders. The client advertises its configured bounded decoders, and the server selects only its configured encoders accepted by the client. The upload coding is an explicit per-request decision. The native Zstandard decoder enforces the HTTP 8 MiB window. Brotli uses a capped native allocator and both native codecs have bounded input and output buffers. The policy accounts for each native allocation reservation and enforces cumulative wire, decoded and expansion limits. [Brotli format](https://www.rfc-editor.org/rfc/rfc7932.html), [Zstandard HTTP window](https://www.rfc-editor.org/rfc/rfc9659.html), [PHP Brotli extension](https://pecl.php.net/package/brotli), [PHP Zstandard extension](https://pecl.php.net/package/zstd).
