"""Independent upload validation using the upstream hyper-h2 state machine."""
import gzip
import io

from h2.events import DataReceived, RequestReceived, StreamEnded, TrailersReceived


def check_gzip_upload(encoded):
    with gzip.GzipFile(fileobj=io.BytesIO(encoded)) as member:
        if member.read(131_073) != b"u" * 131_072:
            raise RuntimeError("Incorrect independently decoded gzip upload")


def verify_upload(stream, connection, multiplex=False, gzip_stream=False):
    expected_path = "/multiplex/one" if multiplex else "/independent"
    reference = "hyper-h2-multiplex" if multiplex else "hyper-h2"
    requests = set()
    trailers = False
    received = 0
    encoded = bytearray()
    ended = False
    sibling_done = False

    def respond(stream_id, body):
        headers = [
            (":status", "200"),
            ("content-type", "text/plain"),
            ("x-reference-server", reference),
        ]
        if gzip_stream:
            body = gzip.compress(body, mtime=0)
            headers.extend([("content-encoding", "gzip"), ("content-length", str(len(body)))])
        connection.send_headers(stream_id, headers)
        if gzip_stream:
            connection.send_data(stream_id, body[:7])
            connection.send_data(stream_id, body[7:])
            connection.send_headers(stream_id, [("x-end", "yes")], end_stream=True)
        else:
            connection.send_data(stream_id, body, end_stream=True)

    while not ended or (multiplex and not sibling_done):
        packet = stream.recv(65_536)
        if not packet:
            raise RuntimeError("Peer disconnected before verified upload completion")
        for event in connection.receive_data(packet):
            if isinstance(event, RequestReceived):
                fields = dict(event.headers)
                expected = {1: ("POST", expected_path)}
                if multiplex:
                    expected[3] = ("GET", "/multiplex/two")
                if (event.stream_id in requests
                        or expected.get(event.stream_id) != (fields.get(":method"), fields.get(":path"))
                        or fields.get(":scheme") != "https"
                        or not fields.get(":authority")):
                    raise RuntimeError("Unexpected upload or sibling request headers")
                if gzip_stream and fields.get("content-encoding") != "gzip":
                    raise RuntimeError("Missing gzip upload content coding")
                requests.add(event.stream_id)
            elif isinstance(event, DataReceived):
                if event.stream_id != 1 or (not gzip_stream and event.data != b"u" * len(event.data)):
                    raise RuntimeError("Incorrect upload payload or stream")
                received += len(event.data)
                if received > 131_072:
                    raise RuntimeError("Upload exceeded exact expected body length")
                if gzip_stream:
                    encoded.extend(event.data)
                connection.acknowledge_received_data(event.flow_controlled_length, event.stream_id)
            elif isinstance(event, TrailersReceived):
                if event.stream_id != 1 or trailers or dict(event.headers) != {"x-upload-complete": "yes"}:
                    raise RuntimeError("Missing, duplicate or unexpected upload trailers")
                trailers = True
            elif isinstance(event, StreamEnded):
                if event.stream_id == 3 and multiplex and 3 in requests and not sibling_done:
                    if received >= 131_072:
                        raise RuntimeError("Upload starved independent sibling")
                    respond(3, b"hyper-h2-second")
                    sibling_done = True
                elif event.stream_id == 1 and not ended:
                    if 1 not in requests or (not gzip_stream and received != 131_072) or not trailers:
                        raise RuntimeError("Upload ended before exact body and trailers")
                    if gzip_stream:
                        check_gzip_upload(encoded)
                    respond(1, b"hyper-h2-first" if multiplex else b"hyper-h2-reference")
                    ended = True
                else:
                    raise RuntimeError("Unexpected stream completion")
        outgoing = connection.data_to_send()
        if outgoing:
            stream.sendall(outgoing)
