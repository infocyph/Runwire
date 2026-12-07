#!/usr/bin/env bash
set -euo pipefail
export RUNWIRE_AUTOLOAD="$PWD/vendor/autoload.php"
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

require getenv('RUNWIRE_AUTOLOAD');

$handler = static function (HttpRequest $request, ResponseWriterInterface $writer): void {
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
    data = json.loads(body)
    print(name, actual, data)
    wanted = {"method": "POST", "cookie": None if name == "missing" else "probe_session=a%2Bb; duplicate=1; duplicate=2; empty=",
              "token_present": name != "missing", "origin_present": name != "missing"}
    if data != wanted:
        failures.append(f"{name}: normalized request metadata mismatch")
if failures:
    raise SystemExit("\n".join(failures))
PY
