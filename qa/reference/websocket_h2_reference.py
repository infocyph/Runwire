"""Independent TLS RFC 8441 peer using hyper-h2 and websockets Sans-I/O framing."""
from pathlib import Path
import selectors
import socket
import ssl
import subprocess
import sys
import time

from h2.config import H2Configuration
from h2.connection import H2Connection
from h2.events import DataReceived, ResponseReceived, RemoteSettingsChanged, StreamEnded, StreamReset
from h2.settings import SettingCodes
from websockets.extensions.permessage_deflate import PerMessageDeflate
from websockets.frames import Frame, OP_BINARY, OP_TEXT, OP_CLOSE
from websockets.protocol import Protocol, Side, State

FIXTURE = Path(__file__).resolve().with_suffix(".php")
DEFLATE = "permessage-deflate; server_no_context_takeover; client_no_context_takeover"


class Peer:
    def __init__(self, sock):
        self.sock = sock
        self.h2 = H2Connection(config=H2Configuration(client_side=True, header_encoding="utf-8"))
        self.h2.initiate_connection()
        self.h2.update_settings({SettingCodes.INITIAL_WINDOW_SIZE: 128})
        self.settings = False
        self.headers = {}
        self.bodies = {}
        self.ended = set()
        self.reset = set()
        self.flush()

    def flush(self):
        wire = self.h2.data_to_send()
        if wire:
            self.sock.sendall(wire)

    def poll(self):
        wire = self.sock.recv(65536)
        if not wire:
            raise RuntimeError("H2 peer closed before exchange finished")
        for event in self.h2.receive_data(wire):
            if isinstance(event, RemoteSettingsChanged):
                setting = event.changed_settings.get(SettingCodes.ENABLE_CONNECT_PROTOCOL)
                if setting is not None:
                    self.settings = setting.new_value == 1
            elif isinstance(event, ResponseReceived):
                self.headers[event.stream_id] = dict(event.headers)
            elif isinstance(event, DataReceived):
                self.bodies.setdefault(event.stream_id, bytearray()).extend(event.data)
                # Keep stream 1's response window exhausted until the sibling succeeds.
                if event.stream_id != 1:
                    self.h2.acknowledge_received_data(event.flow_controlled_length, event.stream_id)
            elif isinstance(event, StreamEnded):
                self.ended.add(event.stream_id)
            elif isinstance(event, StreamReset):
                self.reset.add(event.stream_id)
        self.flush()

    def until(self, predicate):
        deadline = time.monotonic() + 5
        while not predicate():
            if time.monotonic() >= deadline:
                raise TimeoutError("H2 WebSocket peer condition did not settle")
            self.poll()

    def connect(self, stream, origin="https://localhost", compression=False):
        fields = [
            (":method", "CONNECT"), (":scheme", "https"), (":authority", "localhost"),
            (":path", "/echo"), (":protocol", "websocket"), ("sec-websocket-version", "13"),
            ("sec-websocket-protocol", "reference"), ("origin", origin),
        ]
        if compression:
            fields.append(("sec-websocket-extensions", DEFLATE))
        self.h2.send_headers(stream, fields)
        self.flush()
        self.until(lambda: stream in self.headers)

    def get(self, stream, path):
        self.h2.send_headers(stream, [
            (":method", "GET"), (":scheme", "https"), (":authority", "localhost"), (":path", path),
        ], end_stream=True)
        self.flush()
        self.until(lambda: stream in self.ended)

    def send_ws(self, stream, frame, end=False, extensions=None):
        self.h2.send_data(stream, frame.serialize(mask=True, extensions=extensions), end_stream=end)
        self.flush()


def qualify(cert, key):
    process = subprocess.Popen(["php", str(FIXTURE), cert, key], stdout=subprocess.PIPE,
                               stderr=subprocess.PIPE, text=True)
    try:
        with selectors.DefaultSelector() as selector:
            selector.register(process.stdout, selectors.EVENT_READ)
            if not selector.select(5):
                raise RuntimeError("H2 fixture startup timeout")
            address = process.stdout.readline().strip()
        host, port = address.rsplit(":", 1)
        context = ssl.create_default_context(cafile=cert)
        context.minimum_version = ssl.TLSVersion.TLSv1_2
        context.set_alpn_protocols(["h2"])
        with socket.create_connection((host, int(port)), timeout=5) as raw:
            with context.wrap_socket(raw, server_hostname="localhost") as sock:
                assert sock.version() in ("TLSv1.2", "TLSv1.3")
                assert sock.selected_alpn_protocol() == "h2"
                peer = Peer(sock)
                peer.until(lambda: peer.settings)
                peer.connect(1)
                assert peer.headers[1] == {":status": "200", "sec-websocket-protocol": "reference"}, peer.headers[1]
                peer.send_ws(1, Frame(OP_BINARY, b"x" * 8192))
                peer.until(lambda: len(peer.bodies.get(1, b"")) == 128)
                peer.get(3, "/sibling")
                assert peer.bodies[3] == b"sibling" and len(peer.bodies[1]) == 128
                peer.h2.increment_flow_control_window(16384, stream_id=1)
                peer.flush()
                peer.until(lambda: len(peer.bodies[1]) >= 8196)
                peer.send_ws(1, Frame(OP_TEXT, b"hello"))
                peer.until(lambda: len(peer.bodies[1]) >= 8203)
                peer.connect(5, compression=True)
                assert peer.headers[5] == {
                    ":status": "200", "sec-websocket-protocol": "reference",
                    "sec-websocket-extensions": DEFLATE,
                }, peer.headers[5]
                deflate = PerMessageDeflate(True, True, 15, 15)
                payload = b"independent public bytes " * 96
                peer.send_ws(5, Frame(OP_TEXT, payload), extensions=[deflate])
                peer.until(lambda: bool(peer.bodies.get(5)))
                compressed = bytes(peer.bodies[5])
                assert compressed[0] & 0x40 and len(compressed) < len(payload)
                ws_deflate = Protocol(Side.CLIENT, state=State.OPEN)
                ws_deflate.extensions = [deflate]
                ws_deflate.receive_data(compressed)
                assert [(frame.opcode, frame.data) for frame in ws_deflate.events_received()] == [(OP_TEXT, payload)]
                peer.h2.reset_stream(5)
                peer.flush()
                peer.connect(7, "https://denied.test")
                assert peer.headers[7][":status"] == "403"
                peer.h2.end_stream(7)
                peer.send_ws(1, Frame(OP_CLOSE, b"\x03\xe8"), end=True)
                peer.until(lambda: 1 in peer.ended)
                ws = Protocol(Side.CLIENT, state=State.OPEN)
                ws.receive_data(bytes(peer.bodies[1]))
                frames = ws.events_received()
                assert [(frame.opcode, frame.data) for frame in frames] == [
                    (OP_BINARY, b"x" * 8192), (OP_TEXT, b"hello"), (OP_CLOSE, b"\x03\xe8"),
                ], frames
                peer.get(9, "/finish")
                assert peer.bodies[9] == b"finished" and not peer.reset
        out, err = process.communicate(timeout=6)
        assert process.returncode == 0 and "PASS h2 websocket" in out, (out, err)
    finally:
        if process.poll() is None:
            process.kill()
            process.communicate(timeout=5)


if __name__ == "__main__":
    qualify(*sys.argv[1:3])
    print("Independent HTTP/2 extended CONNECT TLS, stream pressure, deflate, reset, origin and sibling exchange passed")
