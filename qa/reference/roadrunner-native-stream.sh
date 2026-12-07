#!/usr/bin/env bash
set -euo pipefail
rr="$1"
port="$2"
export RUNWIRE_AUTOLOAD="$PWD/vendor/autoload.php"
root="$(mktemp -d)"
pid=""
cleanup() {
    if [ -n "$pid" ]; then
        kill -TERM "$pid" 2>/dev/null || :
        wait "$pid" 2>/dev/null || :
    fi
    cat "$root/rr.log" 2>/dev/null || :
    rm -rf "$root"
}
trap cleanup EXIT
cat > "$root/worker.php" <<'PHP'
<?php
declare(strict_types=1);

use Infocyph\Runwire\Loop\SelectLoop;
use Spiral\RoadRunner\Http\Exception\StreamStoppedException;
use Spiral\RoadRunner\Http\HttpWorker;
use Spiral\RoadRunner\Message\Command\StreamStop;
use Spiral\RoadRunner\Payload;
use Spiral\RoadRunner\Worker;

require getenv('RUNWIRE_AUTOLOAD');
$worker = Worker::create();
$http = new HttpWorker($worker);
$evidence = [];
while (($request = $http->waitRequest()) !== null) {
    $path = parse_url($request->uri, PHP_URL_PATH);
    if ($path === '/evidence') {
        $http->respond(200, json_encode($evidence, JSON_THROW_ON_ERROR), ['content-type' => ['application/json']]);
        continue;
    }
    if ($path === '/push') {
        $evidence = ['pid' => getmypid(), 'produced' => 0, 'stopped' => false, 'finally' => 0, 'returned' => false];
        $streamWorker = $worker->withStreamMode();
        $streamHttp = new HttpWorker($streamWorker);
        try {
            for ($index = 0; $index < 20; ++$index) {
                if ($streamWorker->getPayload(StreamStop::class) !== null) {
                    $streamWorker->respond(new Payload(''));
                    $evidence['stopped'] = true;
                    break;
                }
                $streamHttp->respond(200, 'native-chunk-' . $index . "\n", ['content-type' => ['application/octet-stream']], false);
                ++$evidence['produced'];
                $loop = new SelectLoop();
                $loop->delay(0.1, $loop->stop(...));
                $loop->run();
            }
            if (!$evidence['stopped']) {
                $streamHttp->respond(200, '', [], true);
            }
        } finally {
            ++$evidence['finally'];
            unset($streamHttp, $streamWorker);
        }
        $evidence['returned'] = true;
        continue;
    }
    if ($path !== '/stream') {
        $http->respond(200, 'healthy');
        continue;
    }
    $evidence = ['pid' => getmypid(), 'produced' => 0, 'stopped' => false, 'finally' => 0, 'returned' => false];
    $body = (static function () use (&$evidence): Generator {
        try {
            for ($index = 0; $index < 20; ++$index) {
                ++$evidence['produced'];
                yield 'native-chunk-' . $index . "\n";
                $loop = new SelectLoop();
                $loop->delay(0.1, $loop->stop(...));
                $loop->run();
            }
        } catch (StreamStoppedException) {
            $evidence['stopped'] = true;
        } finally {
            ++$evidence['finally'];
        }
    })();
    $http->respond(200, $body, ['content-type' => ['application/octet-stream']]);
    $evidence['returned'] = true;
}
PHP
cat > "$root/.rr.yaml" <<YAML
version: '3'
server:
  command: "php $root/worker.php"
  relay: pipes
  env:
    RR_MODE: "http"
    RR_RELAY: "pipes"
http:
  address: 127.0.0.1:$port
  pool:
    num_workers: 1
    max_jobs: 0
logs:
  level: error
YAML
php -l "$root/worker.php"
"$rr" serve -c "$root/.rr.yaml" > "$root/rr.log" 2>&1 &
pid=$!
ready=false
for attempt in $(seq 1 40); do
    if curl -fsS --max-time 1 "http://127.0.0.1:$port/health" >/dev/null 2>&1; then
        ready=true
        break
    fi
    sleep 0.25
done
test "$ready" = true
python3 - "$port" <<'PY'
import http.client
import json
import socket
import struct
import sys
import time

port = int(sys.argv[1])

def request(path):
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=8)
    try:
        conn.request("GET", path)
        response = conn.getresponse()
        if response.status != 200:
            raise RuntimeError(f"Unexpected HTTP {response.status} for {path}")
        return response.read()
    finally:
        conn.close()

def qualify(path, label):
    body = request(path)
    if body != b"".join(f"native-chunk-{i}\n".encode() for i in range(20)):
        raise SystemExit(f"{label} connected control did not deliver every chunk")
    control = json.loads(request("/evidence"))
    print(f"{label}_CONTROL", json.dumps(control, sort_keys=True))
    if control.get("produced") != 20 or control.get("stopped") or control.get("finally") != 1 or not control.get("returned"):
        raise SystemExit(f"{label} connected control did not finish correctly")

    with socket.create_connection(("127.0.0.1", port), timeout=3) as peer:
        peer.sendall(f"GET {path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n".encode())
        received = b""
        while b"native-chunk-0" not in received:
            chunk = peer.recv(4096)
            if not chunk:
                raise RuntimeError(f"{label} did not start streaming")
            received += chunk
            if len(received) > 65536:
                raise RuntimeError(f"Unexpected {label} response")
        peer.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))

    time.sleep(2.3)
    disconnect = json.loads(request("/evidence"))
    print(f"{label}_DISCONNECT", json.dumps(disconnect, sort_keys=True))
    if request("/health") != b"healthy":
        raise SystemExit(f"{label} worker did not recover")
    if disconnect.get("pid") != control.get("pid") or not disconnect.get("stopped") or not disconnect.get("returned") or disconnect.get("finally") != 1 or not 0 < disconnect.get("produced", 0) < 20:
        raise SystemExit(f"{label} did not prove same-worker stream-stop: {disconnect!r}")


qualify("/stream", "RR_NATIVE_STREAM")
qualify("/push", "RR_NATIVE_PUSH")
# Repeat the push path after cancellation to check stream-mode state isolation.
qualify("/push", "RR_NATIVE_PUSH_REPEAT")
PY
