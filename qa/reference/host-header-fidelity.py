"""Check exposed host headers without reconstructing lost wire metadata."""
import http.client
import sys

connection = http.client.HTTPConnection("127.0.0.1", int(sys.argv[1]), timeout=5)
try:
    connection.request("GET", sys.argv[2] + "?case=header-fidelity", headers={"Cookie": "session=a+b; literal=%2F"})
    response = connection.getresponse()
    assert response.status == 200, response.status
    assert response.read() == b"ok"
    fields = {}
    for name, value in response.getheaders():
        fields.setdefault(name.lower(), []).append(value)
    assert fields["set-cookie"] == ["first=one; Path=/", "second=two; Path=/"], fields
    assert fields["x-runwire-repeat"] == ["one", "two"], fields
    assert fields["x-cookie-observed"] == ["session=a+b; literal=%2F"], fields
finally:
    connection.close()
