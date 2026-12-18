"""Seeded, bounded independent HTTP/1.1 and HTTP/2 wire acceptance.

Run only against the local native fixture. h11 and hyper-h2 are independent
protocol oracles; explicitly stricter Runwire framing rules are intentional.
"""
import contextlib
import json
import os
from pathlib import Path
import random
import signal
import socket
import ssl
import subprocess
import sys
import tempfile
import time

import h11
from h2.config import H2Configuration
from h2.connection import H2Connection
from h2.events import ConnectionTerminated, DataReceived, ResponseReceived, StreamEnded
from hyperframe.frame import Frame, HeadersFrame, PingFrame, ContinuationFrame, SettingsFrame, WindowUpdateFrame

ROOT = Path(__file__).resolve().parents[2]
SEED = 42016


@contextlib.contextmanager
def native_server(protocol, cert, key):
    with socket.socket() as reservation:
        reservation.bind(("127.0.0.1", 0))
        port = reservation.getsockname()[1]
    args = ["php", str(ROOT / "benchmarks/adaptive_http_server.php"),
            protocol, str(port), "fixed", "2"]
    if protocol == "h2":
        args += [cert, key]
    with tempfile.TemporaryFile() as log:
        process = subprocess.Popen(args, cwd=ROOT, stdout=log, stderr=log,
                                   start_new_session=True)
        try:
            for _ in range(100):
                if process.poll() is not None:
                    raise RuntimeError("Native reference server exited early")
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                        break
                except OSError:
                    time.sleep(0.05)
            else:
                raise RuntimeError("Native reference server did not become ready")
            yield port
        except BaseException:
            log.seek(0)
            sys.stderr.write(log.read(8192).decode("utf-8", "replace"))
            raise
        finally:
            with contextlib.suppress(ProcessLookupError):
                os.killpg(process.pid, signal.SIGTERM)
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                with contextlib.suppress(ProcessLookupError):
                    os.killpg(process.pid, signal.SIGKILL)
                process.wait(timeout=5)


def fragmented_send(peer, data, rng):
    offset = 0
    while offset < len(data):
        size = rng.randint(1, 23)
        peer.sendall(data[offset:offset + size])
        offset += size


def h11_head_accepts(wire):
    parser = h11.Connection(h11.SERVER)
    try:
        parser.receive_data(wire)
        return isinstance(parser.next_event(), h11.Request)
    except h11.RemoteProtocolError:
        return False


def h1_exchange(port, wire, rng):
    with socket.create_connection(("127.0.0.1", port), timeout=3) as peer:
        try:
            fragmented_send(peer, wire, rng)
        except (BrokenPipeError, ConnectionResetError):
            pass
        response = bytearray()
        while len(response) < 131072:
            try:
                data = peer.recv(8192)
            except ConnectionResetError:
                break
            if not data:
                break
            response.extend(data)
        else:
            raise AssertionError("Unbounded HTTP/1 reference response")
    return bytes(response)


def h1_cases(port, rng):
    valid = [
        b"GET /benchmark HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n",
        b"GET /benchmark HTTP/1.1\r\nHost: localhost\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        b"GET /benchmark HTTP/1.1\r\nHost: localhost\r\nContent-Length: 0, 0\r\nConnection: close\r\n\r\n",
    ]
    malformed = {
        "conflicting-length": b"Content-Length: 0\r\nContent-Length: 1\r\n",
        "conflicting-list": b"Content-Length: 0, 1\r\n",
        "invalid-length": b"Content-Length: +0\r\n",
        "empty-length": b"Content-Length:\r\n",
        "unsupported-coding": b"Transfer-Encoding: gzip\r\n",
        "duplicate-coding": b"Transfer-Encoding: chunked\r\nTransfer-Encoding: chunked\r\n",
        "invalid-coding-list": b"Transfer-Encoding: chunked,\r\n",
        "conflicting-framing": b"Transfer-Encoding: chunked\r\nContent-Length: 0\r\n",
        "duplicate-host": b"Host: other.test\r\n",
        "invalid-authority": b"",
        "whitespace-before-colon": b"Content-Length : 0\r\n",
        "obsolete-fold": b"Content-Length: 0\r\n 0\r\n",
        "length-nul": b"Content-Length: 0\x00\r\n",
        "length-vertical-tab": b"Content-Length: \x0b0\r\n",
        "coding-semicolon": b"Transfer-Encoding: chunked;foo=bar\r\n",
        "coding-leading-comma": b"Transfer-Encoding: ,chunked\r\n",
    }
    sentinel = valid[0]
    evidence = []
    for wire in valid:
        assert h11_head_accepts(wire), "Independent parser rejected positive control"
        reply = h1_exchange(port, wire, rng)
        assert reply.startswith(b"HTTP/1.1 200") and reply.endswith(b"ok"), reply[:300]
    for name, fields in malformed.items():
        host = b"localhost:65536" if name == "invalid-authority" else b"localhost"
        head = b"GET /benchmark HTTP/1.1\r\nHost: " + host + b"\r\n" + fields + b"\r\n"
        for _ in range(3):
            reply = h1_exchange(port, head + sentinel, rng)
            assert b"HTTP/1.1 200" not in reply, (name, reply[:300])
            assert not reply or reply.startswith((b"HTTP/1.1 400", b"HTTP/1.1 413",
                                                  b"HTTP/1.1 431")), (name, reply[:300])
        evidence.append({"case": name, "h11_head_accepts": h11_head_accepts(head),
                         "runwire_rejects": True, "fragmented_trials": 3})
    assert h1_exchange(port, sentinel, rng).endswith(b"ok")
    return {"positive_controls": len(valid) + 1, "negative_cases": evidence}


@contextlib.contextmanager
def h2_peer(port, cert):
    context = ssl.create_default_context(cafile=cert)
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    context.set_alpn_protocols(["h2"])
    with socket.create_connection(("127.0.0.1", port), timeout=3) as raw:
        with context.wrap_socket(raw, server_hostname="localhost") as peer:
            assert peer.selected_alpn_protocol() == "h2"
            client = H2Connection(H2Configuration(client_side=True, header_encoding="utf-8"))
            client.initiate_connection()
            peer.sendall(client.data_to_send())
            # Read peer SETTINGS and send its ACK before injecting faulty frames.
            while True:
                packet = peer.recv(65536)
                if not packet:
                    raise AssertionError("H2 preface rejected")
                client.receive_data(packet)
                pending = client.data_to_send()
                if pending:
                    peer.sendall(pending)
                    break
            yield peer, client


def h2_positive(port, cert, rng):
    with h2_peer(port, cert) as (peer, client):
        client.send_headers(1, [(":method", "GET"), (":scheme", "https"),
                                (":authority", "localhost"), (":path", "/benchmark")],
                            end_stream=True)
        fragmented_send(peer, client.data_to_send(), rng)
        data = bytearray()
        status = None
        while True:
            packet = peer.recv(65536)
            if not packet:
                raise AssertionError("H2 response ended prematurely")
            for event in client.receive_data(packet):
                if isinstance(event, ResponseReceived):
                    status = dict(event.headers).get(":status")
                if isinstance(event, DataReceived):
                    data.extend(event.data)
                    assert len(data) <= 2
                    client.acknowledge_received_data(event.flow_controlled_length, event.stream_id)
                if isinstance(event, StreamEnded):
                    assert status == "200" and data == b"xx"
                    return
                if isinstance(event, ConnectionTerminated):
                    raise AssertionError("Positive H2 control received GOAWAY")
            pending = client.data_to_send()
            if pending:
                peer.sendall(pending)


def h2_goaway(peer, limit=262144):
    # Independent hyperframe decoder; malformed outbound frames fail parsing.
    buffer = bytearray()
    total = 0
    while total < limit:
        packet = peer.recv(65536)
        if not packet:
            break
        total += len(packet)
        buffer.extend(packet)
        while len(buffer) >= 9:
            frame, length = Frame.parse_frame_header(memoryview(bytes(buffer[:9])))
            if len(buffer) < 9 + length:
                break
            frame.parse_body(memoryview(bytes(buffer[9:9 + length])))
            del buffer[:9 + length]
            if frame.type == 7:
                return int(frame.error_code)
    raise AssertionError("No bounded GOAWAY evidence for invalid HTTP/2 input")


def h2_cases(port, cert, rng):
    h2_positive(port, cert, rng)
    # Use raw hyperframe for deliberately invalid messages that hyper-h2
    # correctly refuses to generate through its public protocol API.
    bad_hpack = HeadersFrame(1)
    bad_hpack.flags.add("END_HEADERS")
    bad_hpack.flags.add("END_STREAM")
    bad_hpack.data = b"\xff" * 16
    continuation = ContinuationFrame(1)
    continuation.flags.add("END_HEADERS")
    continuation.data = b"\x82"
    ping = PingFrame(0)
    ping.opaque_data = b"12345678"
    invalid_window = SettingsFrame(0)
    invalid_window.settings[4] = 0x80000000
    invalid_frame_size = SettingsFrame(0)
    invalid_frame_size.settings[5] = 16383
    zero_credit = WindowUpdateFrame(0)
    zero_credit.window_increment = 0
    unfinished_headers = HeadersFrame(1)
    unfinished_headers.data = b"\x82"
    cases = [
        ("invalid-hpack-integer", bad_hpack.serialize(), 9),
        ("unexpected-continuation", continuation.serialize(), 1),
        ("interrupted-headers", unfinished_headers.serialize() + ping.serialize(), 1),
        ("oversized-frame-declaration", bytes.fromhex("004001000000000001"), 6),
        ("invalid-initial-window", invalid_window.serialize(), 3),
        ("invalid-max-frame-size", invalid_frame_size.serialize(), 1),
        ("zero-connection-credit", zero_credit.serialize(), 1),
        ("control-flood", ping.serialize() * 1500, 11),
    ]
    evidence = []
    positives = 1
    for name, wire, code in cases:
        trials = 1 if name == "control-flood" else 3
        for _ in range(trials):
            with h2_peer(port, cert) as (peer, _):
                if name == "control-flood":
                    peer.sendall(wire)
                else:
                    fragmented_send(peer, wire, rng)
                observed = h2_goaway(peer)
                assert observed == code, (name, observed, code)
            # A malformed connection must not poison subsequent native admission.
            h2_positive(port, cert, rng)
            positives += 1
        evidence.append({"case": name, "goaway_code": code, "trials": trials})
    return {"positive_controls": positives, "negative_cases": evidence}


def main():
    rng = random.Random(SEED)
    with tempfile.TemporaryDirectory() as tmp:
        cert, key = str(Path(tmp) / "cert.pem"), str(Path(tmp) / "key.pem")
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes",
                        "-days", "1", "-subj", "/CN=localhost",
                        "-addext", "subjectAltName=DNS:localhost",
                        "-keyout", key, "-out", cert], check=True,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        with native_server("http1", cert, key) as port:
            h1 = h1_cases(port, rng)
        with native_server("h2", cert, key) as port:
            h2 = h2_cases(port, cert, rng)
    print(json.dumps({"schema": 1, "seed": SEED, "correctness_passed": True,
                      "http1": h1, "http2": h2}, sort_keys=True))


if __name__ == "__main__":
    main()
