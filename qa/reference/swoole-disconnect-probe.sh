#!/usr/bin/env bash
set -euo pipefail
root="$(mktemp -d)"
cd "$root"
cat > server.php <<'PHP'
<?php
declare(strict_types=1);

$serverClass = extension_loaded('swoole') ? 'Swoole\\Http\\Server' : 'OpenSwoole\\Http\\Server';
$coroutineClass = extension_loaded('swoole') ? 'Swoole\\Coroutine' : 'OpenSwoole\\Coroutine';
$server = new $serverClass('127.0.0.1', 18793);
$server->set(['worker_num' => 1, 'enable_coroutine' => true]);
$server->on('Request', static function (object $request, object $response) use ($coroutineClass): void {
    $path = $request->server['request_uri'];
    if ($path !== '/control' && $path !== '/disconnect') {
        $response->end('healthy');
        return;
    }

    $observe = static fn (): ?bool => method_exists($response, 'isWritable') ? $response->isWritable() : null;
    $result = ['before' => $observe(), 'first_write' => $response->write('runwire-probe-start')];
    $coroutineClass::sleep(0.5);
    $result['after'] = $observe();
    try {
        $result['second_write'] = $response->write('runwire-probe-end');
        $result['end'] = $response->end();
    } catch (Throwable $error) {
        $result['exception'] = $error::class;
    } finally {
        file_put_contents(substr($path, 1) . '.json', json_encode($result, JSON_THROW_ON_ERROR));
    }
});
$server->start();
PHP
php -l server.php
php server.php > server.log 2>&1 &
pid=$!
cleanup() {
    kill "$pid" 2>/dev/null || :
    wait "$pid" 2>/dev/null || :
    cat server.log
    cd /
    rm -rf "$root"
}
trap cleanup EXIT
ready=false
for attempt in $(seq 1 40); do
    if curl -fsS --max-time 1 http://127.0.0.1:18793/health > /dev/null; then
        ready=true
        break
    fi
    sleep 0.25
done
test "$ready" = true
curl -fsS --max-time 5 http://127.0.0.1:18793/control > control.body
grep -Fq 'runwire-probe-start' control.body
grep -Fq 'runwire-probe-end' control.body
python3 - <<'PY'
import socket
import struct

with socket.create_connection(("127.0.0.1", 18793), timeout=3) as peer:
    peer.sendall(b"GET /disconnect HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n")
    received = b""
    while b"runwire-probe-start" not in received:
        chunk = peer.recv(4096)
        if not chunk:
            raise RuntimeError("disconnect probe did not receive first response bytes")
        received += chunk
        if len(received) > 65536:
            raise RuntimeError("disconnect probe received an unexpected response")
    peer.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))
PY
for attempt in $(seq 1 40); do
    if [ -s disconnect.json ]; then
        break
    fi
    sleep 0.1
done
python3 - <<'PY'
import json
from pathlib import Path

control = json.loads(Path("control.json").read_text())
disconnect = json.loads(Path("disconnect.json").read_text())
print("NATIVE_CONTROL", json.dumps(control, sort_keys=True))
print("NATIVE_DISCONNECT", json.dumps(disconnect, sort_keys=True))
if control.get("first_write") is not True or control.get("second_write") is not True or control.get("end") is not True:
    raise SystemExit("connected control did not complete native response")
if disconnect.get("first_write") is not True:
    raise SystemExit("disconnect was not established after the first native write")
# The disconnect outcome is evidence, not a preselected capability claim.
PY
test "$(curl -fsS --max-time 5 http://127.0.0.1:18793/health)" = healthy
