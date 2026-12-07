"""Exercise a real hosted response, disconnect a client, and report the observed contract."""

import http.client
import json
import socket
import struct
import sys
import time


port = int(sys.argv[1])
path = sys.argv[2]


def request(case):
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=8)
    try:
        conn.request("GET", f"{path}?case={case}")
        response = conn.getresponse()
        return response.status, response.read()
    finally:
        conn.close()


status, body = request("disconnect-control")
if status != 200 or body != b"runwire-probe-startrunwire-probe-end":
    raise SystemExit(f"Connected control failed: {status} {body!r}")
status, body = request("disconnect-evidence")
control = json.loads(body)
print("HOST_CONTROL", json.dumps(control, sort_keys=True))
if status != 200 or not control.get("completed") or any(
    control.get(key) != "accepted" for key in ("first", "second", "end")
):
    raise SystemExit("Connected control did not complete the Runwire response")

early_chunk = False
with socket.create_connection(("127.0.0.1", port), timeout=3) as peer:
    peer.sendall(
        f"GET {path}?case=disconnect-probe HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n".encode()
    )
    peer.settimeout(0.5)
    received = b""
    try:
        while len(received) < 65536:
            chunk = peer.recv(4096)
            if not chunk:
                break
            received += chunk
            if b"runwire-probe-start" in received:
                early_chunk = True
                break
    except TimeoutError:
        # A buffered host may not expose the first chunk before the producer finishes.
        pass
    peer.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))

# The next request is also a worker recovery control. Allow the single
# persistent worker to finish the bounded producer or restart after failure.
time.sleep(2.2)
status, body = request("disconnect-evidence")
if status != 200:
    raise SystemExit(f"Host did not recover after disconnect: HTTP {status}")
evidence = json.loads(body)
print("HOST_DISCONNECT", json.dumps({
    "first_chunk_observed": early_chunk,
    "evidence": evidence,
}, sort_keys=True))
if path == "/index.php":
    if not early_chunk or evidence.get("pid") != control.get("pid"):
        raise SystemExit("FrankenPHP disconnect did not exercise the same streaming worker")
    expected = {
        "case": "disconnect", "first": "accepted", "second": "closed",
        "end": "closed", "reason": "transport_cancelled", "completed": True,
        "exception": None, "abort_before_flush": 1,
    }
    if any(evidence.get(key) != value for key, value in expected.items()):
        raise SystemExit(f"FrankenPHP cancellation mismatch: {evidence!r}")

status, body = request("after-disconnect")
if status != 200 or not isinstance(json.loads(body), dict):
    raise SystemExit("Subsequent normal host request failed")

# Do not mistake absence of evidence, successful IPC writes, or buffering
# for remote-disconnect notification. Capability decisions follow this probe.
