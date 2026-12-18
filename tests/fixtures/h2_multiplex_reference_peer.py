#!/usr/bin/env python3
"""Independent upstream hyper-h2 server proving two streams on one TLS socket."""
from __future__ import annotations

import socket
import ssl
import sys
import time

from h2.config import H2Configuration
from h2.connection import H2Connection
from h2.events import PingAckReceived, RequestReceived, StreamReset
from hyperframe.frame import GoAwayFrame
from h2_upload_reference import verify_upload

modes = ("default", "flow", "cancel", "slow", "ping", "deadline", "head", "reset", "goaway", "upload", "managed-fixed-h2", "managed-h2", "managed-h1", "managed-upload", "managed-policy-h2", "managed-policy-h1", "managed-deadline", "managed-slow")
if len(sys.argv) not in (3, 4) or (len(sys.argv) == 4 and sys.argv[3] not in modes):
    raise SystemExit("Expected certificate, private key, and optional reference mode")
mode = sys.argv[3] if len(sys.argv) == 4 else "default"
flow_mode = mode == "flow"
cancel_mode = mode in ("cancel", "deadline", "managed-deadline")
slow_mode = mode in ("slow", "managed-slow")

context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.minimum_version = ssl.TLSVersion.TLSv1_2
context.set_alpn_protocols(["http/1.1"] if mode.endswith("-h1") else ["h2"])
context.load_cert_chain(sys.argv[1], sys.argv[2])

def managed_response(index, path, authorization):
    if path != ("/multiplex/one" if index == 0 else "/multiplex/two"):
        raise RuntimeError("Pooled policy request path mismatch")
    if authorization != "Reference test":
        raise RuntimeError("Same-origin credential lost during policy attempt")
    if index == 0:
        return 302, [("location", "/multiplex/two")], b"hidden-redirect"
    if index == 1:
        return 503, [("retry-after", "0")], b"hidden-retry"
    return 200, [], b"reference-final"


def managed_h1(stream, policy_mode):
    import h11

    conn = h11.Connection(h11.SERVER)
    expected = 3 if policy_mode else 2
    for index in range(expected):
        request = None
        while True:
            event = conn.next_event()
            if event is h11.NEED_DATA:
                packet = stream.recv(65536)
                if not packet:
                    raise RuntimeError("Pooled H1 socket closed before reuse")
                conn.receive_data(packet)
                continue
            if isinstance(event, h11.Request):
                request = event
            elif isinstance(event, h11.EndOfMessage):
                break
            else:
                raise RuntimeError("Unexpected H1 reference event")
        if request is None or request.method != b"GET":
            raise RuntimeError("Missing H1 GET request")
        path = request.target.decode("ascii")
        if policy_mode:
            authorization = dict(request.headers).get(b"authorization", b"").decode("ascii")
            status, headers, body = managed_response(index, path, authorization)
        else:
            if path != ("/multiplex/one" if index == 0 else "/multiplex/two"):
                raise RuntimeError("Pooled H1 request order mismatch")
            status, headers = 200, []
            body = b"hyper-h2-first" if index == 0 else b"hyper-h2-second"
        headers.append(("content-length", str(len(body))))
        stream.sendall(conn.send(h11.Response(status_code=status, headers=headers))
                       + conn.send(h11.Data(data=body)) + conn.send(h11.EndOfMessage()))
        conn.start_next_cycle()


def managed_h2_policy(stream, connection):
    count = 0
    while count < 3:
        packet = stream.recv(65536)
        if not packet:
            raise RuntimeError("Pooled H2 socket closed before policy completion")
        for event in connection.receive_data(packet):
            if isinstance(event, RequestReceived):
                fields = dict(event.headers)
                if event.stream_id != 1 + 2 * count or fields.get(":method") != "GET":
                    raise RuntimeError("Unexpected H2 pooled policy stream")
                status, headers, body = managed_response(count, fields.get(":path"),
                                                        fields.get("authorization"))
                connection.send_headers(event.stream_id, [(":status", str(status)), *headers])
                connection.send_data(event.stream_id, body, end_stream=True)
                count += 1
        pending = connection.data_to_send()
        if pending:
            stream.sendall(pending)


with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as server:
    server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    server.bind(("127.0.0.1", 0))
    server.listen(1)
    server.settimeout(8)
    print(server.getsockname()[1], flush=True)
    raw, _ = server.accept()
    with context.wrap_socket(raw, server_side=True) as stream:
        stream.settimeout(8)
        if mode.endswith("-h1"):
            if stream.selected_alpn_protocol() != "http/1.1":
                raise RuntimeError("Independent peer requires actual H1 ALPN fallback")
            managed_h1(stream, mode == "managed-policy-h1")
            time.sleep(0.25)
            sys.exit(0)
        if stream.selected_alpn_protocol() != "h2":
            raise RuntimeError("Independent peer requires negotiated TLS h2")
        connection = H2Connection(H2Configuration(client_side=False, header_encoding="utf-8"))
        # Preserve the independent peer's default SETTINGS (including ENABLE_PUSH=0).
        connection.initiate_connection()
        stream.sendall(connection.data_to_send())

        if mode == "managed-policy-h2":
            managed_h2_policy(stream, connection)
            time.sleep(0.25)
            sys.exit(0)

        if mode in ("upload", "managed-upload"):
            verify_upload(stream, connection, multiplex=True)
            time.sleep(0.25)
            sys.exit(0)

        requests = {}
        reset_seen = False
        while len(requests) < 2:
            packet = stream.recv(65_536)
            if not packet:
                raise RuntimeError("Peer disconnected before concurrent H2 requests")
            for event in connection.receive_data(packet):
                if isinstance(event, StreamReset) and event.stream_id == 1:
                    if event.error_code != 8:
                        raise RuntimeError("Expected client CANCEL error code")
                    reset_seen = True
                if not isinstance(event, RequestReceived):
                    continue
                headers = dict(event.headers)
                method = "HEAD" if mode == "head" and event.stream_id == 1 else "GET"
                if headers.get(":method") != method or headers.get(":scheme") != "https":
                    raise RuntimeError("Peer sent an invalid H2 method or scheme")
                if headers.get(":authority") is None:
                    raise RuntimeError("Peer omitted original TLS origin")
                requests[event.stream_id] = headers.get(":path")
            pending = connection.data_to_send()
            if pending:
                stream.sendall(pending)

        if requests != {1: "/multiplex/one", 3: "/multiplex/two"}:
            raise RuntimeError(f"Expected two concurrent H2 streams, got {requests!r}")
        if cancel_mode:
            # The genuine client must send RST_STREAM on request one while
            # keeping stream three and the authenticated TLS socket alive.
            stream.settimeout(5)
            while not reset_seen:
                packet = stream.recv(65_536)
                if not packet:
                    raise RuntimeError("Missing H2 RST_STREAM before sibling completion")
                for event in connection.receive_data(packet):
                    if isinstance(event, StreamReset) and event.stream_id == 1:
                        if event.error_code != 8:
                            raise RuntimeError("Expected client CANCEL error code")
                        reset_seen = True
            connection.send_headers(3, [
                (":status", "200"),
                ("content-type", "text/plain"),
                ("x-reference-server", "hyper-h2-multiplex"),
            ])
            connection.send_data(3, b"hyper-h2-second", end_stream=True)
            stream.sendall(connection.data_to_send())
            time.sleep(0.25)
            sys.exit(0)

        if mode == "ping":
            payload = b"runwire!"
            connection.ping(payload)
            stream.sendall(connection.data_to_send())
            while True:
                packet = stream.recv(65_536)
                if not packet:
                    raise RuntimeError("Peer disconnected before PING acknowledgment")
                events = connection.receive_data(packet)
                if any(isinstance(event, PingAckReceived) and event.ping_data == payload for event in events):
                    break

        if mode in ("reset", "goaway", "head"):
            def send_response(stream_id, body, head=False):
                headers = [
                    (":status", "200"),
                    ("content-type", "text/plain"),
                    ("x-reference-server", "hyper-h2-multiplex"),
                ]
                if head:
                    headers.append(("content-length", "4096"))
                connection.send_headers(stream_id, headers, end_stream=head)
                if not head:
                    connection.send_data(stream_id, body, end_stream=True)

            if mode == "reset":
                connection.reset_stream(1, error_code=8)
                send_response(3, b"hyper-h2-second")
            elif mode == "goaway":
                # hyper-h2's close_connection() prevents subsequent stream writes;
                # emit a standard GOAWAY frame directly to exercise graceful draining.
                goaway = GoAwayFrame(0)
                goaway.last_stream_id = 1
                goaway.error_code = 0
                stream.sendall(goaway.serialize())
                send_response(1, b"hyper-h2-first")
            else:
                send_response(3, b"hyper-h2-second")
                send_response(1, b"", head=True)
            stream.sendall(connection.data_to_send())
            time.sleep(0.25)
            sys.exit(0)

        if slow_mode:
            # Keep stream three pending while completing stream one first;
            # a connection-wide stall must not starve the healthy sibling.
            connection.send_headers(3, [
                (":status", "200"),
                ("content-type", "text/plain"),
                ("x-reference-server", "hyper-h2-multiplex"),
            ])
            connection.send_data(3, b"slow-", end_stream=False)
            stream.sendall(connection.data_to_send())
            time.sleep(0.10)
            connection.send_headers(1, [
                (":status", "200"),
                ("content-type", "text/plain"),
                ("x-reference-server", "hyper-h2-multiplex"),
            ])
            connection.send_data(1, b"hyper-h2-first", end_stream=True)
            stream.sendall(connection.data_to_send())
            time.sleep(0.10)
            connection.send_data(3, b"second", end_stream=True)
            stream.sendall(connection.data_to_send())
            time.sleep(0.25)
            sys.exit(0)

        # Respond to stream three before stream one to expose false one-shot owners.
        connection.send_headers(3, [
            (":status", "200"),
            ("content-type", "text/plain"),
            ("x-reference-server", "hyper-h2-multiplex"),
        ])
        if not flow_mode:
            connection.send_data(3, b"hyper-h2-second", end_stream=True)
        connection.send_headers(1, [
            (":status", "200"),
            ("content-type", "text/plain"),
            ("x-reference-server", "hyper-h2-multiplex"),
        ])
        if not flow_mode:
            connection.send_data(1, b"hyper-h2-first", end_stream=True)
            stream.sendall(connection.data_to_send())
            time.sleep(0.25)
        else:
            # Each body exceeds both HTTP/2's initial stream and connection
            # receive windows. A client that fails to return consumed credit
            # will deadlock without sending complete, correct responses.
            pending = {3: b"3" * 131_072, 1: b"1" * 131_072}
            offsets = {3: 0, 1: 0}
            stream.sendall(connection.data_to_send())
            deadline = time.monotonic() + 6.0
            while offsets:
                if time.monotonic() > deadline:
                    raise RuntimeError(f"H2 flow-pressure stalled at {offsets!r}")
                progressed = False
                for stream_id in (3, 1):
                    if stream_id not in offsets:
                        continue
                    available = min(
                        connection.local_flow_control_window(stream_id),
                        connection.max_outbound_frame_size,
                        8_192,
                        len(pending[stream_id]) - offsets[stream_id],
                    )
                    if available <= 0:
                        continue
                    start = offsets[stream_id]
                    end = start + available
                    connection.send_data(
                        stream_id,
                        pending[stream_id][start:end],
                        end_stream=end == len(pending[stream_id]),
                    )
                    offsets[stream_id] = end
                    if end == len(pending[stream_id]):
                        del offsets[stream_id]
                    progressed = True
                outgoing = connection.data_to_send()
                if outgoing:
                    stream.sendall(outgoing)
                if not progressed:
                    packet = stream.recv(65_536)
                    if not packet:
                        raise RuntimeError("H2 peer closed before credit replenishment")
                    connection.receive_data(packet)
            time.sleep(0.25)

print("multiplex-reference-ok", file=sys.stderr)
