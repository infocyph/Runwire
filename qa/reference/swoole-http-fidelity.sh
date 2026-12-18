#!/usr/bin/env bash
set -euo pipefail
export RUNWIRE_AUTOLOAD="$PWD/vendor/autoload.php"
probe="$PWD/qa/reference/host-resource-churn.py"
framing_probe="$PWD/qa/reference/host-framing-probe.py"
root="$(mktemp -d)"
mkdir -p "$root/evidence"
cd "$root"
cat > server.php <<'PHP'
<?php
declare(strict_types=1);

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime\Driver\SwooleDriver;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use Infocyph\Runwire\SwooleOptions;
use Infocyph\Runwire\Tests\Fixtures\HostResourceProbe;

require getenv('RUNWIRE_AUTOLOAD');

$coroutineClass = extension_loaded('swoole') ? 'Swoole\\Coroutine' : 'OpenSwoole\\Coroutine';
$resourceProbe = new HostResourceProbe();
$handler = static function (HttpRequest $request, ResponseWriterInterface $writer) use ($coroutineClass, $resourceProbe): void {
    if ($resourceProbe->handle($request, $writer)) {
        return;
    }
    if ($request->target === '/disconnect') {
        $terminal = 0;
        $writer->onTerminal(static function () use (&$terminal): void {
            ++$terminal;
        });
        $request->context->observeCompletion(static function (): void {
            file_put_contents('evidence/disconnect-completed', "complete\n", FILE_APPEND);
        });
        $first = $writer->write('runwire-disconnect-start');
        $coroutineClass::sleep(1);
        $second = $writer->write('runwire-disconnect-end');
        $later = $writer->end();
        file_put_contents('evidence/disconnect.json', json_encode([
            'first' => $first->state->value,
            'second' => $second->state->value,
            'later' => $later->state->value,
            'ended' => $writer->isEnded(),
            'reason' => $request->context->cancellation->reason()?->value,
            'terminal' => $terminal,
        ], JSON_THROW_ON_ERROR));
        $request->context->cancellation->throwIfCancelled();
        return;
    }
    if ($request->target === '/sibling') {
        $coroutineClass::sleep(2);
        $writer->end($request->context->cancelled() ? 'cancelled' : 'healthy');
        return;
    }
    $payload = json_encode([
        'method' => $request->method,
        'cookie' => $request->headers->first('cookie'),
        'token_present' => $request->headers->first('x-csrf-token') === 'synthetic-token',
        'origin_present' => $request->headers->first('origin') === 'https://example.test',
    ], JSON_THROW_ON_ERROR);
    $status = match ($request->target) {
        '/reject' => 419,
        '/forbidden' => 403,
        '/custom' => 499,
        '/redirect' => 302,
        '/empty' => 204,
        default => 200,
    };
    if ($status === 204) {
        $writer->start(204);
        $writer->end();
        return;
    }
    $writer->start($status, Headers::fromArray([
        'content-type' => 'application/json',
        'content-length' => (string) strlen($payload),
        'set-cookie' => ['first=one; Path=/', 'second=two; Path=/'],
        'x-runwire-repeat' => ['one', 'two'],
    ]));
    $writer->end($payload);
};
$driver = new SwooleDriver(new SwooleOptions(host: '127.0.0.1', port: 18792, workerCount: 1));
$driver->run(new RuntimeApplication($handler));
PHP
php -l server.php
php server.php > evidence/server.log 2>&1 &
pid=$!
cleanup() {
    kill "$pid" 2>/dev/null || :
    wait "$pid" 2>/dev/null || :
    cat evidence/server.log
    cd /
    rm -rf "$root"
}
trap cleanup EXIT
ready=false
for attempt in $(seq 1 40); do
    if curl -fsS --max-time 1 http://127.0.0.1:18792/health > /dev/null; then
        ready=true
        break
    fi
    sleep 0.25
done
test "$ready" = true
for endpoint in accept reject forbidden custom redirect empty; do
    : > "evidence/$endpoint.json"
    curl -sS --max-time 5 -X POST \
        -H 'Cookie: probe_session=a%2Bb; duplicate=1; duplicate=2; empty=' \
        -H 'Origin: https://example.test' \
        -H 'X-CSRF-Token: synthetic-token' \
        -D "evidence/$endpoint.headers" \
        -o "evidence/$endpoint.json" \
        -w '%{http_code}\n' \
        "http://127.0.0.1:18792/$endpoint" > "evidence/$endpoint.status"
done
curl -sS --max-time 5 -X POST -o evidence/missing.json \
    -w '%{http_code}\n' http://127.0.0.1:18792/reject > evidence/missing.status
python3 - <<'PY'
import json
from pathlib import Path

expected = {"accept": 200, "reject": 419, "forbidden": 403, "custom": 499, "redirect": 302, "empty": 204, "missing": 419}
failures = []
for name, status in expected.items():
    actual = int(Path(f"evidence/{name}.status").read_text())
    body = Path(f"evidence/{name}.json").read_text()
    if actual != status:
        failures.append(f"{name}: wire status {actual}, expected {status}")
    if name == "empty":
        if body != "":
            failures.append("empty: unexpected response body")
        continue
    if name != "missing":
        fields = {}
        for line in Path(f"evidence/{name}.headers").read_text().splitlines():
            if ":" in line:
                field, value = line.split(":", 1)
                fields.setdefault(field.lower(), []).append(value.strip())
        if fields.get("set-cookie") != ["first=one; Path=/", "second=two; Path=/"] or fields.get("x-runwire-repeat") != ["one", "two"]:
            failures.append(f"{name}: repeated response headers lost: {fields!r}")
    data = json.loads(body)
    print(name, actual, data)
    wanted = {"method": "POST", "cookie": None if name == "missing" else "probe_session=a%2Bb; duplicate=1; duplicate=2; empty=",
              "token_present": name != "missing", "origin_present": name != "missing"}
    if data != wanted:
        failures.append(f"{name}: normalized request metadata mismatch")
if failures:
    raise SystemExit("\n".join(failures))
PY
python3 - <<'PY'
import http.client
import socket
import struct
import time
from pathlib import Path
import json

with socket.create_connection(("127.0.0.1", 18792), timeout=3) as peer:
    peer.sendall(b"GET /disconnect HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n")
    received = b""
    while b"runwire-disconnect-start" not in received:
        chunk = peer.recv(4096)
        if not chunk:
            raise RuntimeError("Runwire disconnect fixture did not start")
        received += chunk
        if len(received) > 65536:
            raise RuntimeError("Unexpected Runwire disconnect response")
    peer.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))

sibling = http.client.HTTPConnection("127.0.0.1", 18792, timeout=5)
try:
    sibling.request("GET", "/sibling")
    response = sibling.getresponse()
    body = response.read()
    if response.status != 200 or body != b"healthy":
        raise SystemExit(f"Sibling request was affected: {response.status} {body!r}")
finally:
    sibling.close()

for _ in range(40):
    if Path("evidence/disconnect-completed").is_file():
        break
    time.sleep(0.1)
actual = json.loads(Path("evidence/disconnect.json").read_text())
expected = {
    "first": "accepted", "second": "closed", "later": "closed",
    "ended": True, "reason": "transport_cancelled", "terminal": 1,
}
print("RUNWIRE_DISCONNECT", json.dumps(actual, sort_keys=True))
if actual != expected:
    raise SystemExit(f"Runwire transport cancellation mismatch: {actual!r}")
if Path("evidence/disconnect-completed").read_text() != "complete\n":
    raise SystemExit("Runwire request did not complete exactly once")
PY
curl -fsS --max-time 5 http://127.0.0.1:18792/health >/dev/null
python3 "$probe" 18792 /probe
python3 "$framing_probe" 18792 /health
