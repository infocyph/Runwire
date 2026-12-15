"""Exercise request-owned resources repeatedly in the same real host worker."""
import http.client
import json
import sys

port, path = int(sys.argv[1]), sys.argv[2]
results = []
for _ in range(33):
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    try:
        connection.request("GET", path + "?case=resource-churn")
        response = connection.getresponse()
        assert response.status == 200, response.status
        results.append(json.loads(response.read()))
    finally:
        connection.close()

assert len({item["pid"] for item in results}) == 1, results
assert len({item["request_id"] for item in results}) == len(results), results
for index, item in enumerate(results, 1):
    assert item["sequence"] == index and item["completed"] == index - 1, item
    assert item["fresh"] and item["file"] and item["pool"], item
    assert item["memory_bytes"] > 0 and item["fd_count"] > 0, item
# FD/allocator series are evidence, not an invented universal bound on
# the embedding host's native memory, threads or descriptors.
print(json.dumps({"host_resource_churn": results}, separators=(",", ":")))
