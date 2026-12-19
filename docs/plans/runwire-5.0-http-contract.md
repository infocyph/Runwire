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
