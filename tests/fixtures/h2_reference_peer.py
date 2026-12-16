#!/usr/bin/env python3
"""Independent hyper-h2 TLS/ALPN reference peer for Runwire client conformance.

This file uses the upstream hyper-h2 state machine, never Runwire HPACK/frame
code. The PR-only CI lane installs a pinned test-only hyper-h2 dependency.
"""
from __future__ import annotations

import gzip
import socket
import ssl
import struct
import sys
import time

import h11
from h2.config import H2Configuration
from h2.connection import H2Connection
from h2.events import RequestReceived
from h2_upload_reference import check_gzip_upload, verify_upload

negative_modes = {
    "push-one-strict": (struct.pack("!HI", 2, 1), 0, 0, 1),
    "push-one-auto": (struct.pack("!HI", 2, 1), 0, 0, 1),
    "malformed-settings": (b"\x00", 0, 0, 6),
    "wrong-stream": (b"", 0, 1, 1),
    "first-ack": (b"", 1, 0, 1),
}
modes = {"http1", "deny", "omit-push", "informational-h1", "informational-h2", "redirect-h2", "retry-h2", "sni-h2", "upload-strict", "upload-auto", "response-trailers", "gzip-h1", "gzip-h2", *negative_modes}
if len(sys.argv) not in (3, 4) or (len(sys.argv) == 4 and sys.argv[3] not in modes):
    raise SystemExit("Expected certificate, private key and optional reference mode")
mode = sys.argv[3] if len(sys.argv) == 4 else "default"
http1_mode = mode in ("http1", "deny", "informational-h1", "gzip-h1")
deny_mode = mode == "deny"


def read_exact(stream, length):
    result = bytearray()
    while len(result) < length:
        chunk = stream.recv(length - len(result))
        if not chunk:
            raise RuntimeError("Peer closed before complete HTTP/2 frame")
        result.extend(chunk)
    return bytes(result)


def verify_rejected_settings(stream):
    payload, flags, stream_id, error_code = negative_modes[mode]
    # Construct intentionally invalid frames independently of Runwire and hyper-h2 validation.
    stream.sendall(len(payload).to_bytes(3, "big") + bytes([4, flags]) + struct.pack("!I", stream_id) + payload)
    if read_exact(stream, 24) != b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n":
        raise RuntimeError("Missing client connection preface")
    header = read_exact(stream, 9)
    length = int.from_bytes(header[:3], "big")
    if header[3:] != b"\x04\x00\x00\x00\x00\x00" or length != 6:
        raise RuntimeError("Expected initial client SETTINGS")
    if read_exact(stream, length) != struct.pack("!HI", 2, 0):
        raise RuntimeError("Client did not disable server push")
    header = read_exact(stream, 9)
    length = int.from_bytes(header[:3], "big")
    if header[3:] != b"\x07\x00\x00\x00\x00\x00" or length != 8:
        raise RuntimeError("Expected GOAWAY, never a request or SETTINGS acknowledgment")
    if read_exact(stream, length) != struct.pack("!II", 0, error_code):
        raise RuntimeError("Incorrect connection error or last peer stream ID")
    if stream.recv(1):
        raise RuntimeError("Application bytes followed rejected SETTINGS")

def redirect_exchange(stream, first):
    if stream.selected_alpn_protocol() != "h2":
        raise RuntimeError("Redirect peer requires verified H2")
    connection = H2Connection(H2Configuration(client_side=False, header_encoding="utf-8"))
    connection.initiate_connection()
    stream.sendall(connection.data_to_send())
    while True:
        packet = stream.recv(65_536)
        if not packet:
            raise RuntimeError("Redirect request closed before validation")
        for event in connection.receive_data(packet):
            if not isinstance(event, RequestReceived):
                continue
            fields = dict(event.headers)
            if fields.get(":method") != "GET" or fields.get(":path") != ("/redirect" if first and mode == "redirect-h2" else "/independent"):
                raise RuntimeError("Unexpected redirect request")
            if fields.get(":scheme") != "https" or not fields.get(":authority"):
                raise RuntimeError("Invalid redirect authority")
            if first:
                if mode == "retry-h2":
                    connection.send_headers(event.stream_id, [(":status", "503"), ("retry-after", "0"), ("content-length", "7")])
                else:
                    connection.send_headers(event.stream_id, [(":status", "302"), ("location", "/independent"), ("content-length", "7")])
                connection.send_data(event.stream_id, b"discard", end_stream=True)
            else:
                connection.send_headers(event.stream_id, [(":status", "200"), ("content-type", "text/plain"), ("x-reference-server", "hyper-h2")])
                connection.send_data(event.stream_id, b"hyper-h2-reference", end_stream=True)
            stream.sendall(connection.data_to_send())
            time.sleep(0.1)
            return
        pending = connection.data_to_send()
        if pending:
            stream.sendall(pending)


def verify_h1_gzip(stream):
    connection = h11.Connection(h11.SERVER, max_incomplete_event_size=16_384)
    encoded = bytearray()
    requested = False
    while True:
        event = connection.next_event()
        if event is h11.NEED_DATA:
            chunk = stream.recv(8192)
            if not chunk:
                raise RuntimeError("Incomplete gzip HTTP/1.1 upload")
            connection.receive_data(chunk)
        elif isinstance(event, h11.Request):
            fields = dict(event.headers)
            if (requested or event.method != b"POST" or event.target != b"/independent"
                    or fields.get(b"content-encoding") != b"gzip"
                    or not fields.get(b"host", b"").startswith(b"127.0.0.1:")):
                raise RuntimeError("Unexpected gzip HTTP/1.1 request")
            requested = True
        elif isinstance(event, h11.Data):
            if not requested or len(encoded) + len(event.data) > 131_072:
                raise RuntimeError("Unbounded or misplaced gzip upload bytes")
            encoded.extend(event.data)
        elif isinstance(event, h11.EndOfMessage):
            if not requested or dict(event.headers) != {b"x-upload-complete": b"yes"}:
                raise RuntimeError("Missing gzip HTTP/1.1 upload trailers")
            check_gzip_upload(encoded)
            break
        else:
            raise RuntimeError("Unexpected HTTP/1.1 peer event")
    body = gzip.compress(b"hyper-h2-h1-fallback", mtime=0)
    response = h11.Response(status_code=200, headers=[
        (b"content-type", b"text/plain"),
        (b"x-reference-server", b"hyper-h2-fallback"),
        (b"content-encoding", b"gzip"),
        (b"content-length", str(len(body)).encode()),
        (b"connection", b"close"),
    ])
    stream.sendall(connection.send(response))
    stream.sendall(connection.send(h11.Data(data=body[:7])))
    stream.sendall(connection.send(h11.Data(data=body[7:])))
    stream.sendall(connection.send(h11.EndOfMessage()))


context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.minimum_version = ssl.TLSVersion.TLSv1_2
context.set_alpn_protocols(["http/1.1"] if http1_mode else ["h2"])
context.load_cert_chain(sys.argv[1], sys.argv[2])
if mode == "sni-h2":
    def verify_sni(stream, name, context):
        if name != "localhost":
            raise ssl.SSLError("Expected the exact DNS origin in SNI")
    context.set_servername_callback(verify_sni)

with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as server:
    server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    server.bind(("127.0.0.1", 0))
    server.listen(1)
    server.settimeout(8)
    print(server.getsockname()[1], flush=True)

    if mode in ('redirect-h2', 'retry-h2'):
        for first in (True, False):
            raw, _ = server.accept()
            with context.wrap_socket(raw, server_side=True) as stream:
                stream.settimeout(8)
                redirect_exchange(stream, first)
        print('reference-ok', file=sys.stderr)
        raise SystemExit(0)

    raw, _ = server.accept()
    with context.wrap_socket(raw, server_side=True) as stream:
        stream.settimeout(8)
        if deny_mode:
            # A strict H2 client may fail TLS ALPN or abort when it sees H1.
            # Neither outcome may put an HTTP request on this socket.
            stream.settimeout(3)
            try:
                forbidden = stream.recv(4_096)
            except (OSError, TimeoutError):
                forbidden = b""
            if forbidden:
                raise RuntimeError("Strict H2 policy transmitted a forbidden H1 request")
        elif mode in negative_modes:
            if stream.selected_alpn_protocol() != "h2":
                raise RuntimeError("Negative SETTINGS requires H2 ALPN")
            verify_rejected_settings(stream)
        elif mode in ("upload-strict", "upload-auto", "gzip-h2"):
            if stream.selected_alpn_protocol() != "h2":
                raise RuntimeError("Upload requires verified H2 ALPN")
            connection = H2Connection(H2Configuration(client_side=False, header_encoding="utf-8"))
            connection.initiate_connection()
            stream.sendall(connection.data_to_send())
            verify_upload(stream, connection, gzip_stream=mode == "gzip-h2")
            time.sleep(0.25)
        elif mode == "gzip-h1":
            verify_h1_gzip(stream)
            time.sleep(0.25)
        elif http1_mode:
            if stream.selected_alpn_protocol() != "http/1.1":
                raise RuntimeError("Independent fallback peer requires explicit TLS ALPN http/1.1")
            incoming = b""
            while b"\r\n\r\n" not in incoming:
                chunk = stream.recv(4_096)
                if not chunk or len(incoming) + len(chunk) > 16_384:
                    raise RuntimeError("Invalid or oversized independent HTTP/1.1 request")
                incoming += chunk
            if not incoming.startswith(b"GET /independent HTTP/1.1\r\n"):
                raise RuntimeError("Unexpected HTTP/1.1 fallback request line")
            if b"host: 127.0.0.1:" not in incoming.lower():
                raise RuntimeError("HTTP/1.1 fallback request did not retain origin")
            body = b"hyper-h2-h1-fallback"
            response = (
                b"HTTP/1.1 200 OK\r\n"
                b"Content-Type: text/plain\r\n"
                b"X-Reference-Server: hyper-h2-fallback\r\n"
                b"Content-Length: " + str(len(body)).encode() + b"\r\n"
                b"Connection: close\r\n\r\n" + body
            )
            if mode == "informational-h1":
                stream.sendall(b"HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 103 Early Hints\r\nLink: </style.css>; rel=preload\r\n\r\n")
            stream.sendall(response)
            time.sleep(0.25)
        else:
            if stream.selected_alpn_protocol() != "h2":
                raise RuntimeError("H2 reference peer expected verified ALPN h2")
            connection = H2Connection(H2Configuration(client_side=False, header_encoding="utf-8"))
            # Preserve the independent peer's default SETTINGS (including ENABLE_PUSH=0).
            connection.initiate_connection()
            settings = connection.data_to_send()
            if mode == "omit-push":
                # Preserve all other initial settings, removing only the six-byte push entry.
                payload = settings[9:]
                payload = b"".join(payload[i:i + 6] for i in range(0, len(payload), 6)
                                   if payload[i:i + 2] != b"\x00\x02")
                settings = len(payload).to_bytes(3, "big") + settings[3:9] + payload
            stream.sendall(settings)
            responded = False
            while not responded:
                packet = stream.recv(65_536)
                if not packet:
                    raise RuntimeError("H2 request closed before reference validation")
                for event in connection.receive_data(packet):
                    if not isinstance(event, RequestReceived):
                        continue
                    fields = dict(event.headers)
                    if (fields.get(":method") != "GET" or fields.get(":path") != "/independent"):
                        raise RuntimeError("Unexpected H2 request headers")
                    if fields.get(":scheme") != "https" or fields.get(":authority") is None:
                        raise RuntimeError("Unverified H2 target pseudo headers")
                    if mode == "informational-h2":
                        connection.send_headers(event.stream_id, [(":status", "100")])
                        connection.send_headers(event.stream_id, [(":status", "103"), ("link", "</style.css>; rel=preload")])
                    connection.send_headers(event.stream_id, [
                        (":status", "200"),
                        ("content-type", "text/plain"),
                        ("x-reference-server", "hyper-h2"),
                    ])
                    if mode == "response-trailers":
                        connection.send_data(event.stream_id, b"hyper-h2-reference", pad_length=7)
                        connection.send_headers(event.stream_id, [("x-end", "yes")], end_stream=True)
                    else:
                        connection.send_data(event.stream_id, b"hyper-h2-reference", end_stream=True)
                    responded = True
                pending = connection.data_to_send()
                if pending:
                    stream.sendall(pending)
            time.sleep(0.25)  # Let the client observe END_STREAM before peer EOF.
print("reference-ok", file=sys.stderr)
