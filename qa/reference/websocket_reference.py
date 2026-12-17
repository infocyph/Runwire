"""Real RFC 6455 peer qualification against upstream websockets, not Runwire codecs."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import selectors
import socket
import ssl
import subprocess
import sys
import threading
import time

from websockets.exceptions import ConnectionClosedOK
from websockets.extensions.permessage_deflate import ClientPerMessageDeflateFactory, ServerPerMessageDeflateFactory
from websockets.sync.client import connect
from websockets.sync.server import serve

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = ROOT / "qa/reference/websocket_reference.php"
COUNT = 12


def php(*args):
    return ["php", str(FIXTURE), *args]


def check_php_server(cert="", key="", compression=False):
    context = ssl.create_default_context(cafile=cert) if cert else None
    if context is not None:
        context.minimum_version = ssl.TLSVersion.TLSv1_2
    process = subprocess.Popen(php("server", "", cert, key, "deflate" if compression else ""), stdout=subprocess.PIPE,
                               stderr=subprocess.PIPE, text=True)
    try:
        with selectors.DefaultSelector() as selector:
            selector.register(process.stdout, selectors.EVENT_READ)
            if not selector.select(8):
                raise RuntimeError("Runwire reference listener did not become ready")
            address = process.stdout.readline().strip()
        if not address.startswith("127.0.0.1:"):
            raise RuntimeError(f"Unexpected listener address: {address!r}")
        uri = ("wss://" if cert else "ws://") + address + "/reference"
        slow_ready = threading.Event()
        sibling_done = threading.Event()

        extensions = ([ClientPerMessageDeflateFactory(server_no_context_takeover=True,
                                                   client_no_context_takeover=True,
                                                   client_max_window_bits=None)] if compression else None)

        def exercise(index):
            with connect(uri, **({"ssl": context} if context else {}), subprotocols=["reference"], compression=None, extensions=extensions,
                         open_timeout=5, close_timeout=5, max_size=1 << 20) as peer:
                assert peer.subprotocol == "reference"
                assert bool(peer.protocol.extensions) == compression
                peer.send(["reference-", "€", str(index)])
                assert peer.recv(timeout=5) == f"reference-€{index}"
                peer.send([b"a" * 8192, b"b" * 8192])
                if index == 0:
                    slow_ready.set()
                    assert sibling_done.wait(5), "Stalled reader blocked another peer"
                assert peer.recv(timeout=5) == b"a" * 8192 + b"b" * 8192
                assert peer.ping(b"reference").wait(5), "Missing peer PONG"
                if index != 0:
                    sibling_done.set()
                peer.close(code=1000, reason="reference done")

        with ThreadPoolExecutor(max_workers=4) as workers:
            slow = workers.submit(exercise, 0)
            assert slow_ready.wait(5)
            siblings = [workers.submit(exercise, i) for i in range(1, COUNT)]
            slow.result(timeout=15)
            for index, future in enumerate(siblings, start=1):
                try:
                    future.result(timeout=15)
                except Exception as error:
                    raise RuntimeError(f"Independent server peer {index} failed: {uri}, compression={compression}") from error
        out, err = process.communicate(timeout=10)
        assert process.returncode == 0 and f"PASS {COUNT} {COUNT * 2}" in out, (out, err)
    except BaseException:
        if process.poll() is None:
            process.kill()
        out, err = process.communicate(timeout=5)
        print(f"Independent PHP server exited {process.returncode}: stdout={out!r}, stderr={err!r}", file=sys.stderr, flush=True)
        raise
    finally:
        if process.poll() is None:
            process.kill()
            process.communicate(timeout=5)


def check_php_client(cert="", key="", compression=False):
    context = None
    if cert:
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.minimum_version = ssl.TLSVersion.TLSv1_2
        context.load_cert_chain(cert, key)
        context.set_alpn_protocols(["http/1.1"])
    listener = socket.socket()
    listener.bind(("127.0.0.1", 0))
    listener.listen(32)
    port = listener.getsockname()[1]
    completed = []
    failures = []
    lock = threading.Lock()

    def handle(peer):
        try:
            assert peer.subprotocol == "reference"
            assert bool(peer.protocol.extensions) == compression
            assert peer.recv(timeout=8) == b"b" * 16384
            assert peer.ping(b"reference").wait(5), "Missing Runwire PONG"
            peer.send([b"b" * 8192, b"b" * 8192])
            try:
                peer.recv(timeout=8)
                raise AssertionError('Unexpected application message after echo')
            except ConnectionClosedOK:
                pass
            assert peer.close_code == 1000 and peer.close_reason == "reference done"
            with lock:
                completed.append(True)
        except BaseException as exc:
            with lock:
                failures.append(repr(exc))
            raise

    extensions = ([ServerPerMessageDeflateFactory(server_no_context_takeover=True,
                                                   client_no_context_takeover=True)] if compression else None)
    with serve(handle, sock=listener, ssl=context, subprotocols=["reference"],
               compression=None, extensions=extensions, close_timeout=5, max_size=1 << 20) as server:
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            result = subprocess.run(php("client", str(port), cert, "", "deflate" if compression else ""), capture_output=True,
                                    text=True, timeout=40)
            assert result.returncode == 0 and f"PASS {COUNT} {COUNT}" in result.stdout, (
                result.stdout, result.stderr, failures)
            deadline = time.monotonic() + 5
            while len(completed) < COUNT and not failures and time.monotonic() < deadline:
                time.sleep(0.01)
            assert len(completed) == COUNT and not failures, failures
        finally:
            server.shutdown()
            thread.join(timeout=5)


if __name__ == "__main__":
    cert, key = sys.argv[1:3]
    for material in [("", ""), (cert, key)]:
        for compression in [False, True]:
            for repetition in range(5 if material[0] else 1):
                print(f"Independent server: {'wss' if material[0] else 'ws'}, compression={compression}, repetition={repetition + 1}", flush=True)
                check_php_server(*material, compression=compression)
            print(f"Independent client: {'wss' if material[0] else 'ws'}, compression={compression}", flush=True)
            check_php_client(*material, compression=compression)
    print("Independent ws/wss client/server fragmentation, deflate, close and churn passed")
