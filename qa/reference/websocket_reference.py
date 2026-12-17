"""Real RFC 6455 peer qualification against upstream websockets, not Runwire codecs."""
import asyncio
from pathlib import Path
import selectors
import ssl
import subprocess
import sys

from websockets.exceptions import ConnectionClosedOK
from websockets.extensions.permessage_deflate import ClientPerMessageDeflateFactory, ServerPerMessageDeflateFactory
from websockets.asyncio.client import connect
from websockets.asyncio.server import serve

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

        async def exercise_peers():
            slow_ready = asyncio.Event()
            sibling_done = asyncio.Event()
            slots = asyncio.Semaphore(4)
            extensions = ([ClientPerMessageDeflateFactory(server_no_context_takeover=True,
                                                       client_no_context_takeover=True,
                                                       client_max_window_bits=None)] if compression else None)

            async def exercise(index):
                try:
                    async with slots, connect(uri, **({"ssl": context} if context else {}), subprotocols=["reference"],
                                              compression=None, extensions=extensions, open_timeout=5, close_timeout=5,
                                              max_size=1 << 20) as peer:
                        assert peer.subprotocol == "reference"
                        assert bool(peer.protocol.extensions) == compression
                        await peer.send(["reference-", "€", str(index)])
                        assert await asyncio.wait_for(peer.recv(), 5) == f"reference-€{index}"
                        await peer.send([b"a" * 8192, b"b" * 8192])
                        if index == 0:
                            slow_ready.set()
                            try:
                                await asyncio.wait_for(sibling_done.wait(), 5)
                            except TimeoutError as error:
                                raise AssertionError("Stalled reader blocked another peer") from error
                        assert await asyncio.wait_for(peer.recv(), 5) == b"a" * 8192 + b"b" * 8192
                        await asyncio.wait_for(await peer.ping(b"reference"), 5)
                        if index != 0:
                            sibling_done.set()
                        await peer.close(code=1000, reason="reference done")
                except Exception as error:
                    raise RuntimeError(f"Independent server peer {index} failed: {uri}, compression={compression}") from error

            # asyncio serializes each TLS transport's I/O on one loop. The
            # upstream threaded peer reads and writes SSLSocket concurrently.
            async with asyncio.TaskGroup() as peers:
                peers.create_task(asyncio.wait_for(exercise(0), 15))
                await asyncio.wait_for(slow_ready.wait(), 5)
                for index in range(1, COUNT):
                    peers.create_task(asyncio.wait_for(exercise(index), 15))

        asyncio.run(exercise_peers())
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


async def check_php_client(cert="", key="", compression=False):
    context = None
    if cert:
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.minimum_version = ssl.TLSVersion.TLSv1_2
        context.load_cert_chain(cert, key)
        context.set_alpn_protocols(["http/1.1"])
    completed = []
    failures = []
    loop = asyncio.get_running_loop()

    async def handle(peer):
        try:
            assert peer.subprotocol == "reference"
            assert bool(peer.protocol.extensions) == compression
            assert await asyncio.wait_for(peer.recv(), 8) == b"b" * 16384
            await asyncio.wait_for(await peer.ping(b"reference"), 5)
            await peer.send([b"b" * 8192, b"b" * 8192])
            try:
                await asyncio.wait_for(peer.recv(), 8)
                raise AssertionError("Unexpected application message after echo")
            except ConnectionClosedOK:
                pass
            assert peer.close_code == 1000 and peer.close_reason == "reference done"
            completed.append(True)
        except BaseException as exc:
            failures.append(repr(exc))
            raise

    extensions = ([ServerPerMessageDeflateFactory(server_no_context_takeover=True,
                                                   client_no_context_takeover=True)] if compression else None)
    async with serve(handle, "127.0.0.1", 0, ssl=context, subprotocols=["reference"],
                     compression=None, extensions=extensions, close_timeout=5, max_size=1 << 20,
                     backlog=32) as server:
        port = server.sockets[0].getsockname()[1]
        process = await asyncio.create_subprocess_exec(
            *php("client", str(port), cert, "", "deflate" if compression else ""),
            stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.PIPE,
        )
        try:
            out, err = await asyncio.wait_for(process.communicate(), 40)
            assert process.returncode == 0 and f"PASS {COUNT} {COUNT}" in out.decode(), (
                out.decode(errors="replace"), err.decode(errors="replace"), failures)
            deadline = loop.time() + 5
            while len(completed) < COUNT and not failures and loop.time() < deadline:
                await asyncio.sleep(0.01)
            assert len(completed) == COUNT and not failures, failures
        finally:
            if process.returncode is None:
                process.kill()
                await process.communicate()


if __name__ == "__main__":
    cert, key = sys.argv[1:3]
    for material in [("", ""), (cert, key)]:
        for compression in [False, True]:
            for repetition in range(20 if material[0] else 1):
                print(f"Independent server: {'wss' if material[0] else 'ws'}, compression={compression}, repetition={repetition + 1}", flush=True)
                check_php_server(*material, compression=compression)
            for repetition in range(5 if material[0] else 1):
                print(f"Independent client: {'wss' if material[0] else 'ws'}, compression={compression}, repetition={repetition + 1}", flush=True)
                asyncio.run(check_php_client(*material, compression=compression))
    print("Independent ws/wss client/server fragmentation, deflate, close and churn passed")
