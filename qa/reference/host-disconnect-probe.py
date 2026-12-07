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


def qualify():
    status, body = request("disconnect-control")
    chunk_count = 2 if path == "/index.php" else 20
    if status != 200 or body != b"runwire-probe-start" + b"runwire-probe-end" * (chunk_count - 1):
        raise SystemExit(f"Connected control failed: {status} {body!r}")
    status, body = request("disconnect-evidence")
    control = json.loads(body)
    print("HOST_CONTROL", json.dumps(control, sort_keys=True))
    if status != 200 or not control.get("completed") or control.get("completion_calls") != 1 or control.get("chunks") != chunk_count or control.get("terminal") != 1 or any(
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
            "end": "closed", "reason": "transport_cancelled", "completed": True, "completion_calls": 1,
            "exception": "Infocyph\\Runwire\\Exception\\CancelledException", "abort_before_flush": 1, "chunks": 1, "terminal": 1,
        }
        if any(evidence.get(key) != value for key, value in expected.items()):
            raise SystemExit(f"FrankenPHP cancellation mismatch: {evidence!r}")

    else:
        expected = {
            "case": "disconnect", "first": "accepted", "second": "closed",
            "end": "closed", "reason": "transport_cancelled", "completed": True, "completion_calls": 1,
            "exception": "Infocyph\\Runwire\\Exception\\CancelledException", "terminal": 1,
        }
        if not early_chunk or evidence.get("pid") != control.get("pid") or not 0 < evidence.get("chunks", 0) < chunk_count:
            raise SystemExit(f"RoadRunner did not stop the same-worker producer: {evidence!r}")
        if any(evidence.get(key) != value for key, value in expected.items()):
            raise SystemExit(f"RoadRunner cancellation mismatch: {evidence!r}")

    status, body = request("after-disconnect")
    if status != 200 or not isinstance(json.loads(body), dict):
        raise SystemExit("Subsequent normal host request failed")

    if json.loads(body).get("pid") != control.get("pid"):
        raise SystemExit("Host replaced the worker after disconnect")
    return control['pid']


first_pid = qualify()
if qualify() != first_pid:
    raise SystemExit('Repeated cancellation replaced the persistent worker')
