# Runwire

[![Security & Standards](https://github.com/infocyph/Runwire/actions/workflows/security-standards.yml/badge.svg)](https://github.com/infocyph/Runwire/actions/workflows/security-standards.yml)
![Packagist Downloads](https://img.shields.io/packagist/dt/infocyph/Runwire?color=green)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)
![Packagist Version](https://img.shields.io/packagist/v/infocyph/Runwire)
![Packagist PHP Version](https://img.shields.io/packagist/dependency-v/infocyph/Runwire/php)

A high-performance, framework-agnostic process and network runtime for PHP.

Runwire provides the low-level runtime boundary for process supervision, event loops, native network servers, HTTP/1.1 and HTTP/2, host-runtime adaptation, structured coroutines, bounded lifecycle management, and production diagnostics. It is designed to be embedded by frameworks and applications rather than becoming an application framework itself.

Explore the [Runwire documentation](https://docs.infocyph.com/projects/Runwire) for complete
feature walkthroughs, examples, protocol and worker lifecycle guides,
security controls, deployment and migration instructions.

## Requirements

Hard package requirements:

- 64-bit PHP `^8.4` with `ext-filter`;
- Composer.

Install:

```bash
composer require infocyph/runwire
```

Optional runtime capabilities:

| Extension/capability                | Enables                                                                                                              |
| ----------------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| `ext-pcntl` + `ext-posix`       | native prefork supervision, reload, worker replacement/recycle, signals, control operations, privilege reduction     |
| `ext-event`                       | scalable native HTTP event-loop backend for prefork workers; SelectLoop remains the fallback                         |
| `ext-openssl`                     | native TLS and HTTP/2 ALPN                                                                                           |
| `ext-swoole` / `ext-openswoole` | Swoole/OpenSwoole host runtime integration; select `RuntimeDriver::SWOOLE` explicitly when using this host adapter |
| `ext-sockets`                     | optional low-level socket features                                                                                   |
| `ext-zlib`                        | explicit streaming HTTP gzip and bounded WebSocket per-message deflate                                                |
| Optional `runwire_native` build   | Optional native HTTP codecs and Linux non-thread-safe CLI PTY; PTY also needs the trusted session executable             |
| OPcache                             | persistent bytecode caching                                                                                          |

Without PCNTL/POSIX, native CLI uses Runwire's portable single-process runtime. Prefork-only capabilities are not advertised there.

Runwire 4.2 adds bounded pull HTTP streaming, explicit streaming gzip, opt-in WebSocket deflate and native inbound HTTP/2 extended CONNECT. The 5.0 candidate adds opt-in HTTP coding policy for Zstandard, Brotli and gzip, explicit outbound HTTP/2 WebSockets and loop-scoped DNS selection. Inherited socket activation has been removed. Composer installs the PHP runtime without a native build. See the [protocol guide](docs/protocols-3.0.rst), [outbound handbook](docs/outbound-handbook-3.0.rst) and [5.0 migration guide](docs/upgrade-5.0.rst).

## Native HTTP quick start

```php
<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Server;

require __DIR__ . '/vendor/autoload.php';

$server = Server::http(
    '127.0.0.1:8080',
    static function (HttpRequest $request, ResponseWriterInterface $writer): void {
        $writer->end("Hello from Runwire\n");
    },
);

Runtime::create()
    ->listen($server)
    ->run();
```

Run:

```bash
php server.php
curl http://127.0.0.1:8080/
```

## Runtime modes

`RuntimeDriver::AUTO` detects active hosted environments and native CLI capability. The built-in environment probe recognizes active FrankenPHP, RoadRunner, and FPM hosts; otherwise eligible CLI execution resolves to native Runwire. Merely installing Swoole/OpenSwoole does not mark the process as an active Swoole host, so use explicit `RuntimeDriver::SWOOLE` selection when Runwire should use its Swoole/OpenSwoole host adapter.

| Runtime           | Listener/wire owner | Application lifetime                 | Worker pool    |
| ----------------- | ------------------- | ------------------------------------ | -------------- |
| Native prefork    | Runwire             | persistent                           | Runwire        |
| Native portable   | Runwire             | persistent                           | single process |
| FPM               | web server / FPM    | request-scoped from Runwire boundary | host           |
| FrankenPHP        | FrankenPHP          | host/mode dependent                  | host           |
| RoadRunner        | RoadRunner          | persistent                           | host           |
| Swoole/OpenSwoole | Swoole/OpenSwoole   | persistent                           | host           |

Native listeners use:

```php
Runtime::create()->listen($server)->run();
```

Auto-detected host-owned runtimes use:

```php
Runtime::create()->serve($handler);
```

or:

```php
Runtime::create()->serveApplication($applicationFactory);
```

Swoole/OpenSwoole uses the same host-owned serving API, but select the driver explicitly:

```php
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\SwooleOptions;

$options = new RuntimeOptions(
    driver: RuntimeDriver::SWOOLE,
    swoole: new SwooleOptions(
        host: '127.0.0.1',
        port: 9501,
    ),
);

Runtime::create($options)->serve($handler);
```

Either supported Swoole-family extension can back `RuntimeDriver::SWOOLE`. Explicit selection fails startup when neither runtime is available.

Do not combine host-owned serving with a competing Runwire listener.

Swoole-family adapters preserve raw Cookie headers on verified HTTP/1.1 hosts
and numeric final statuses, including application-defined statuses. Raw
Cookie availability over HTTP/2 depends on the installed extension.
Swoole/OpenSwoole,
FrankenPHP and supported RoadRunner streaming workers propagate observed
transport cancellation to the individual request; producers should honor
`WriteState::CLOSED` and request cancellation checkpoints. This is cooperative,
not a guarantee of asynchronous disconnect notification during unrelated work.
PHP-FPM retains its request-scoped contract. See the
[host compatibility guide](docs/host-compatibility-3.0.rst) for prerequisites and limits.

### Portable native contract

Portable native is intentionally not a substitute supervisor:

| Configuration                            | Portable-native behavior |
| ---------------------------------------- | ------------------------ |
| `workers: 0` or `workers: 1`         | One process.             |
| `workers > 1`                          | Startup error.           |
| Worker recycle threshold enabled         | Startup error.           |
| Native control endpoint configured       | Startup error.           |
| Development watcher configured           | Startup error.           |
| Supervisor lifecycle listener configured | Startup error.           |
| Worker privilege-drop policy configured  | Startup error.           |

HTTP/1.1, framed TCP/Unix, and UDP remain available when their platform capabilities are present. External supervision owns process restart/replacement.

## Native protocols

Runwire 4.0 provides:

- HTTP/1.1 over TCP/TLS;
- HTTP/2 over TLS ALPN with HTTP/1.1 fallback;
- RFC 6455 WebSocket upgrade over native HTTP/1.1 and opt-in inbound RFC 8441 over HTTP/2;
- framed TCP and Unix-domain stream servers;
- UDP datagram servers.

All native HTTP versions normalize to the same application-facing `HttpRequest` / `ResponseWriterInterface` contract.

### TLS / HTTP/2

```php
use Infocyph\Runwire\Network\TlsOptions;

$tls = new TlsOptions(
    localCertificate: __DIR__ . '/certs/server.crt',
    privateKey: __DIR__ . '/certs/server.key',
);

$server = Server::http('0.0.0.0:8443', $handler)
    ->withTls($tls);
```

Default ALPN is `h2,http/1.1`. Explicit TLS configuration fails when OpenSSL capability is unavailable; it never becomes plaintext silently.

### Public HTTP/3 at the edge

Runwire 4.0 removes native HTTP/3 and QUIC. Terminate public HTTP/3 at a dedicated edge proxy and forward HTTP/1.1 or HTTP/2 to Runwire. Ordinary UDP is not QUIC, and WebTransport is not implemented. See the [4.0 upgrade guide](docs/upgrade-4.0.rst).

### Protocol scheduling policy

Runwire can tune a small set of **protocol-internal scheduling decisions** without changing the application-facing HTTP contract. The policy is useful when the same server must favor deterministic behavior, lower interactive latency, sustained transfer efficiency, or automatic crossover under changing load.

HTTP/1.1 and HTTP/2 both default to `AdaptivePolicyMode::FIXED` in Runwire 4.0. The other modes are explicit opt-ins because a scheduling profile that helps one workload can hurt another, especially during load transitions or at tail latency.

| Mode           | Why it exists                                                                                          | Use it when                                                                                                                                    | HTTP/1.1 effect                                                                                                   | HTTP/2 effect                                                                                                              |
| -------------- | ------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| `FIXED`      | Predictable, release-certified behavior with no load-state transitions.                                | **Default choice**; use when you want deterministic behavior, have not benchmarked another profile, or operate a mixed/unknown workload. | Keeps the protocol default TCP_NODELAY behavior enabled unless the listener explicitly overrides it.              | Uses the full bounded initial-response fast-path budget; otherwise normal multiplexed scheduling applies.                  |
| `LATENCY`    | Pins the latency-biased state instead of adapting at runtime.                                          | Small interactive responses, RPC-style traffic, or latency-sensitive workloads where repeated measurement shows this profile helps.            | Keeps TCP_NODELAY enabled.                                                                                        | Keeps the larger latency-biased one-shot initial-response budget.                                                          |
| `THROUGHPUT` | Pins the throughput-biased state for sustained/bulk work.                                              | Large or sustained transfers where batching/fewer scheduling interruptions improve measured throughput without unacceptable tail latency.      | Disables TCP_NODELAY by default so TCP may coalesce small writes; an explicit listener socket setting still wins. | Uses the smaller throughput-profile one-shot budget so larger responses fall back to normal multiplexed scheduling sooner. |
| `AUTO`       | Dynamically moves between latency, balanced, and throughput states as protocol-local pressure changes. | Variable workloads **only after** steady-state and transition benchmarks show it is safe for your deployment.                            | Samples a bounded set of recent live connections and chooses the NODELAY default for newly attached connections.  | Adjusts only the bounded initial-response fast-path budget from queue/stream pressure.                                     |

`AUTO` uses integer EWMA smoothing, low/high watermarks, and sustained-sample dwell to avoid rapid state flapping. The internal `BALANCED` state is not a separate public mode; it is one state AUTO may select.

Important boundaries:

| Area                 | Contract                                                                                                                                       |
| -------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| Hard limits          | Scheduling policy **never raises** body, header, frame, stream, connection, queue, flow-control, HPACK, WebSocket, or lifecycle limits.  |
| H1 application point | NODELAY policy is chosen when a connection is attached; existing connections are not retroactively retuned.                                    |
| H1 precedence        | Explicit listener `tcp_nodelay` configuration overrides the protocol policy.                                                                 |
| H2 scope             | Policy affects only the bounded initial-response optimization; normal flow control, multiplexing, fairness, and backpressure remain unchanged. |
| Constructor default  | Standalone `new AdaptiveProtocolPolicy()` defaults to `AUTO`; protocol option objects intentionally supply Runwire 4.0 `FIXED` defaults. |

Use non-default modes only with representative repeated measurements that include throughput, p95/p99 latency, CPU/RSS, backpressure, fairness, and load transitions. See [configuration reference](docs/configuration-reference-3.0.rst) and [production operations](docs/production-operations-3.0.rst) for configuration and deployment guidance.

### Native HTTP/1 WebSocket

```php
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use Infocyph\Runwire\WebSocket\WebSocketUpgrade;

$server = Server::http(
    '0.0.0.0:8080',
    static function (HttpRequest $request, ResponseWriterInterface $writer): void {
        $session = WebSocketUpgrade::accept(
            $request,
            $writer,
            originPolicy: static fn(string $origin, HttpRequest $request): bool =>
                $origin === 'https://example.com',
        );
        if (!$session instanceof WebSocketSession) {
            return;
        }

        $session->onMessage(
            static function (WebSocketSession $session, WebSocketMessage $message): void {
                $result = $message->binary
                    ? $session->sendBinary($message->data)
                    : $session->sendText($message->data);

                if (!$result->accepted()) {
                    $session->close(1011, 'write rejected');
                }
            },
        );
    },
);
```

Native WebSocket serving and outbound `WebSocketClient::connect()` support HTTP/1.1 ws/wss on qualified transports. Outbound wss requires a verified TLS policy. Per-message deflate is opt-in. Native H2 serving supports extended CONNECT when the server uses `new Http2Limits()->withWebSocketConnect()`; outbound `WebSocketClient::connect()` remains HTTP/1.1. Browser requests carrying `Origin` require an explicit application origin policy; that policy complements authentication rather than replacing it.

## Framed TCP example

```php
use Infocyph\Runwire\Protocol\FramedConnection;
use Infocyph\Runwire\Protocol\LineCodec;
use Infocyph\Runwire\StreamServer;

$server = StreamServer::tcp(
    '127.0.0.1:9000',
    static fn(): LineCodec => new LineCodec(),
    static function (string $frame, FramedConnection $connection): void {
        $connection->send('echo:' . $frame);
    },
);

Runtime::create()->listen($server)->run();
```

## Structured coroutines

Runwire includes a lightweight structured-concurrency runtime built on PHP `Fiber` and `LoopInterface`. Coroutine request handlers can also use `ResponseTransfer::stream()` to copy an already-authorized stream into a response with bounded chunks, cancellation, cooperative yielding, and writer backpressure.

```php
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;

$coroutines = new CoroutineRuntime();

$result = $coroutines->run(
    static function (CoroutineScope $scope): array {
        $left = $scope->spawn(static function () use ($scope): string {
            $scope->sleep(0.010);
            return 'left';
        });

        $right = $scope->spawn(static fn(): string => 'right');

        return [$left->await(), $right->await()];
    },
);
```

Structured ownership means a scope does not silently finish while owned children remain live. Cancellation and deadlines propagate through the ownership tree.

Available scheduler-aware primitives include:

- tasks and nested groups;
- futures/deferred values;
- bounded channels;
- semaphores and mutexes;
- barriers;
- task-local state;
- cooperative sleep/yield;
- readable/writable stream waiting;
- request-scoped coroutine execution;
- worker-generation background work;
- coroutine-friendly `AsyncConnection` adaptation.

Runwire does **not** make arbitrary blocking PHP APIs asynchronous.

## Runtime and request context

Runtime and request state are separated by lifetime:

| Context            | Lifetime                    | Contains                                                                                                                                             |
| ------------------ | --------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| `RuntimeContext` | Worker/application lifetime | Driver/mode; worker slot/generation/PID; persistence/concurrency; listener/event-loop/worker-pool ownership; resolved capabilities; runtime metrics. |
| `RequestContext` | Request lifetime            | Request ID; monotonic start/deadline; cancellation token; bounded request attributes; owning `RuntimeContext`.                                     |

Framework integrations should use capability checks instead of driver-name branching for generic behavior:

```php
use Infocyph\Runwire\Runtime\Enum\RuntimeCapability;

if ($context->supports(RuntimeCapability::PERSISTENT)) {
    // worker-lifetime application state is allowed
}

$context->requireCapability(RuntimeCapability::RUNWIRE_COROUTINES);
```

## Application lifecycle

Managed applications follow:

```text
boot
→ warmup
→ ready
→ handle
→ reset
→ ...
→ drain
→ shutdown
```

Frameworks can implement `RuntimeApplicationFactoryInterface` so application construction happens after the concrete runtime context/capabilities are known.

For Swoole/OpenSwoole, `serveApplication()` invokes that factory inside each
actual worker after the host forks. The exact context passed to the factory is
also used by its application requests; its PID and worker slot identify the
current worker. `serve()` likewise creates its built-in application per worker.
Construct framework containers, connections and other process-bound resources
inside the factory. Worker stop/replacement drains and shuts down the worker's
application once, and replacements receive independent contexts and metrics.

Request cleanup is part of the persistent-runtime security boundary. Framework adapters must reset framework-owned request-local state after every request, including failure/cancellation/deadline paths.

## Worker lifecycle

Native prefork supports:

- readiness tracking;
- bounded startup/readiness timeouts;
- process restart/backoff;
- rolling reload;
- worker recycle/replacement;
- lifecycle events;
- optional control socket;
- optional development watcher;
- optional privilege reduction.

When UID-based privilege reduction is configured, Runwire resolves the target account, initializes supplementary groups, sets GID before UID, verifies the final effective identity, and only then proceeds to application bootstrap/readiness. A partial transition fails startup.

Native prefork running as root without worker privilege dropping reports a `SECURITY:` runtime-selection warning. Prefer starting the service unprivileged whenever possible.

## Resource safety

Runwire is designed around bounded state:

- admission limits;
- listener/connection limits;
- request-body/header limits;
- HTTP/2 stream limits;
- response buffering and backpressure;
- HPACK limits;
- event-loop work budgets;
- coroutine tasks/backlogs/waiters;
- diagnostics/status payloads;
- restart/reload/recycle policies.

Treat limit increases as capacity-planning decisions and verify them with soak/load tests.

`WorkerRecyclePolicy::maxMemoryBytes` is based on PHP allocator memory, not process RSS/cgroup/native-extension/kernel memory. Use OS/container memory limits as the hard process-memory boundary.

## Process execution

`ProcessRunner` executes validated argv directly with shell bypass and does not require PCNTL. Its default `allowedExecutables: null` means any validated **absolute** executable path is permitted. Security-sensitive consumers should supply an explicit executable allowlist and bound environment, cwd, stdin, output, and timeout policies.

Runwire 4.1 adds per-run cancellation, heartbeat and idle deadlines, inherited terminal I/O, opt-in parent signal handling, independent capture/stream budgets, and explicitly allowlisted executable lookup and environment inheritance. Known Linux descendants are tracked during termination. Windows PHP 8.5+ supports output capture and streaming; writable subprocess pipes and Windows descendant-tree ownership are not supported. Windows PHP 8.4 supports inherited or null descriptors only.

Runwire 4.2 extends process execution with cooperative and asynchronous handles, plus optional Linux native PTY allocation and resize through `ProcessRunner::startTerminal()` and `TerminalOptions`. Native PTY support requires the installed native extension and session helper; inherited I/O and pipes remain separate modes.

See the security guide before exposing process execution to application-controlled input, and the [process supervision handbook](docs/process-supervision-4.1.rst) for controls, migration and platform limits.

Native prefork `Supervisor` workers also support opt-in per-slot consecutive restart budgets and bounded linear backoff. A confirmed clean self-recycle resets only that slot's streak, without resetting cumulative telemetry. Existing group-wide rolling budgets and exponential backoff remain the defaults. Fatal restart exhaustion exposes typed `SupervisorException` reason, group and slot metadata. See the [native supervision handbook](docs/supervision-handbook-3.0.rst#restart-recycle-and-shutdown).

## Performance

Repository benchmark artifacts are regression/workload evidence, not a universal runtime ranking.

| Comparison dimension | Keep equivalent                                               |
| -------------------- | ------------------------------------------------------------- |
| Platform             | Hardware/runner class and OS.                                 |
| Runtime              | PHP/runtime and extension versions.                           |
| Transport            | Protocol and TLS configuration.                               |
| Topology             | Worker count and concurrency.                                 |
| Workload             | Request/response shape, payload, reuse, and pressure profile. |
| Measurement          | Warmup, duration, trials, and instrumentation.                |

Report throughput together with p50/p95/p99 latency, errors, CPU, and RSS.

See [performance qualification](docs/performance-qa-handbook-3.0.rst) for methodology, measurements and acceptance conditions.

## Future direction

Runwire 4.x prioritizes compatibility, bounded resource use, performance and production stability. A future major release may make selected opt-in capabilities the defaults or modernize incompatible APIs and runtime behavior. See the [public roadmap](docs/roadmap.rst) for proposed directions and migration expectations.

## Security

Do not disclose suspected vulnerabilities in a public issue, discussion or pull request. Follow [SECURITY.md](SECURITY.md) and use [GitHub private vulnerability reporting](https://github.com/infocyph/Runwire/security/advisories/new).

Runwire is protected by [PHPForge](https://github.com/infocyph/PHPForge), which provides automated tests, static and taint analysis, dependency auditing, architecture checks and release-readiness gates. Automated controls do not replace responsible disclosure or manual review.

---

<div align="center">
  <sub><strong>Made with ❤️ for the PHP community</strong></sub><br />
  <sub><a href="LICENSE">MIT Licensed</a></sub><br />
  <a href="https://docs.infocyph.com/projects/Runwire/">Documentation</a> •
  <a href="SECURITY.md">Security</a> •
  <a href="CODE_OF_CONDUCT.md">Code of Conduct</a> •
  <a href="CONTRIBUTING.md">Contributing</a><br />
  <span title="Issue templates" aria-label="Issue templates">🗂️</span>
  <a href="https://github.com/infocyph/Runwire/issues/new?template=bug_report.yml">Bug</a> •
  <a href="https://github.com/infocyph/Runwire/issues/new?template=feature_request.yml">Feature</a> •
  <a href="https://github.com/infocyph/Runwire/issues/new?template=docs_improvement.yml">Documentation</a> •
  <a href="https://github.com/infocyph/Runwire/issues/new?template=question.yml">Question</a> •
  <a href="https://github.com/infocyph/Runwire/issues/new?template=ci_failure.yml">CI failure</a><br />
  <span title="Pull request templates" aria-label="Pull request templates">🔀</span>
  <a href="https://github.com/infocyph/Runwire/compare/main...HEAD?quick_pull=1&template=PULL_REQUEST_TEMPLATE.md">General</a> •
  <a href="https://github.com/infocyph/Runwire/compare/main...HEAD?quick_pull=1&template=bug_fix.md">Bug fix</a> •
  <a href="https://github.com/infocyph/Runwire/compare/main...HEAD?quick_pull=1&template=feature.md">Feature</a> •
  <a href="https://github.com/infocyph/Runwire/compare/main...HEAD?quick_pull=1&template=refactor.md">Refactor</a> •
  <a href="https://github.com/infocyph/Runwire/compare/main...HEAD?quick_pull=1&template=performance.md">Performance</a> •
  <a href="https://github.com/infocyph/Runwire/compare/main...HEAD?quick_pull=1&template=security_reliability.md">Security & reliability</a> •
  <a href="https://github.com/infocyph/Runwire/compare/main...HEAD?quick_pull=1&template=documentation.md">Documentation</a> •
  <a href="https://github.com/infocyph/Runwire/compare/main...HEAD?quick_pull=1&template=maintenance.md">Maintenance</a>
</div>
