"""Bounded loopback ingress checks: the host owns raw HTTP framing."""
import http.client
import socket
import sys

PORT = int(sys.argv[1])
TARGET = sys.argv[2]


def positive():
    peer = http.client.HTTPConnection("127.0.0.1", PORT, timeout=5)
    try:
        peer.request("GET", TARGET, headers={"Connection": "close"})
        reply = peer.getresponse()
        assert reply.status == 200, reply.status
        assert len(reply.read(65537)) <= 65536
    finally:
        peer.close()


def malformed(fields):
    head = f"POST {TARGET} HTTP/1.1\r\nHost: localhost\r\n".encode()
    sentinel = f"GET {TARGET} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n".encode()
    with socket.create_connection(("127.0.0.1", PORT), timeout=5) as peer:
        try:
            peer.sendall(head + fields + b"\r\n" + sentinel)
            peer.shutdown(socket.SHUT_WR)
        except (BrokenPipeError, ConnectionResetError):
            pass
        reply = bytearray()
        while len(reply) < 65536:
            try:
                packet = peer.recv(4096)
            except ConnectionResetError:
                break
            if not packet:
                break
            reply.extend(packet)
        else:
            raise AssertionError("Unbounded response to malformed host request")
    # Reject or terminate the malformed connection without delivering its
    # pipelined sentinel. Do not claim access to the host's consumed wire data.
    assert b"HTTP/1.1 200 " not in reply and b"HTTP/1.0 200 " not in reply, bytes(reply[:300])


positive()
for fields in (
    b"Content-Length: 0\r\nContent-Length: 1\r\n",
    b"Content-Length: 0, 1\r\n",
    b"Content-Length: +0\r\n",
):
    malformed(fields)
    positive()
print("Host malformed length rejection and fresh positive controls passed")
