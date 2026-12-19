# Runwire 4.2 runtime and footprint inventory

Published comparator `6c010c70601d0c9294f832cbee5905f19a393eea`. The [capability inventory](runwire-5.0-baseline-inventory.md) details the seven roadmap features and their backend limitations.

## Ownership and execution boundaries

| Boundary | 4.2 entry points and owners | Evidence anchors |
| --- | --- | --- |
| Runtime and servers | `Runtime::listen()` and `listenActivated()` configure native `Server`, `StreamServer` and `DatagramServer`. `Runtime::run()` selects the supported driver and native topology. Portable workers use `PortableNativeRuntime`; prefork workers are started by `Supervisor`. Native HTTP/stream/datagram workers own listener and connection admission. Hosted `FpmDriver`, `FrankenPhpDriver`, `RoadRunnerDriver` and `SwooleDriver` bind request lifetimes through `RuntimeApplication` while the host owns request dispatch and its reactor. | [Runtime](../../src/Runtime.php), [driver selection](../../src/Runtime/RuntimeSelector.php), [host matrix](../host-compatibility-3.0.rst), [portable runtime](../../.github/workflows/portable-native.yml) |
| Outbound and pools | `Dialer` handles numeric transport and TLS, and `HappyEyeballsDialer` owns address races. `HttpOutboundDispatcher`, `PooledHttpDispatcher` and `HttpSessionManager` own exchange routing. Physical pool permits belong to the route, origin and tenant partitions. H1 reuses an exclusive idle connection. H2 owns multiplexed stream capacity on a physical session. WS hands off the established session to its caller. `DatagramClient` owns its UDP socket and receive deadline. | [Client contracts](../outbound-handbook-3.0.rst), [dialer](../../src/Network/Dialer.php), [session manager](../../src/Http/Client/HttpSessionManager.php), [scope ownership test](../../tests/ConnectionScopeOwnershipTest.php) |
| Reactor, tasks and request scope | `LoopFactory::native()` selects ext-event or portable `SelectLoop`. `SwooleLoop` binds to a host reactor. `CoroutineRuntime` owns task scheduling and `CoroutineScope` owns admission, cancellation and defers. `RequestContext` owns request deadline, cancellation and reset boundaries. `RuntimeContext` carries attached capabilities without implying that each consumer may stop the loop or workers. | [Loop factory](../../src/Loop/LoopFactory.php), [scope](../../src/Coroutine/CoroutineScope.php), [request context](../../src/RequestContext.php), [host ownership regression](../../tests/HostOwnedWorkTest.php) |
| Executor and file I/O | `ProcessExecutor` owns a bounded subprocess pool and worker IPC. `runtime/executor-worker.php` runs the predefined worker operations, including DNS and filesystem operations. `AsyncFileSystem` and `AsyncFileHandle` scope file requests and leased handles to the executor. Worker teardown and file-handle retirement retain their own capacity until cleanup. | [Executor](../../src/Executor/ProcessExecutor.php), [worker entry point](../../runtime/executor-worker.php), [filesystem](../../src/Filesystem/AsyncFileSystem.php), [executor regression](../../tests/ProcessExecutorTest.php) |
| Subprocess and supervision | `ProcessRunner`, `Command`, `ProcessPolicy` and `ProcessControl` configure and run child processes. `AsyncProcess` owns I/O, signals and retirement. `Supervisor`, `WorkerGroup` and `WorkerContext` own prefork slots, restart/reload/recycle budgets and worker resources. Loop, process and descriptor capabilities differ by OS and PHP build. | [Process operations](../process-supervision-4.1.rst), [runner](../../src/Process/ProcessRunner.php), [supervisor](../../src/Supervisor/Supervisor.php), [restart policy tests](../../tests/SupervisorRestartPolicyTest.php), [platform matrix](../../.github/workflows/process-platform.yml) |
| Telemetry and administration | `DiagnosticsPolicy`, `RuntimeMetrics`, `RuntimeTelemetryView` and `LoopDiagnosticsProviderInterface` expose process-local state and opt-in sampling. `TraceContext` and `TraceScope` carry scoped traces. `ControlServer` owns the configured supervisor control endpoint. Existing hooks and snapshots are reviewed at the worker, request and control boundaries. | [Diagnostics policy](../../src/Metrics/DiagnosticsPolicy.php), [runtime metrics](../../src/Metrics/RuntimeMetrics.php), [trace scope](../../src/Tracing/TraceScope.php), [controls](../../src/Control/ControlServer.php) |

## Tracked and packaged footprint

Physical line counts include comments and blanks. Byte counts are uncompressed unless the archive itself is named. The tracked production total includes the native build input. Composer package figures come from the PHP 8.6.1 lane of the [published Release Candidate run](https://github.com/infocyph/Runwire/actions/runs/50218935567), whose isolated install and HTTP smoke passed at the published SHA.

| Scope | Files | Bytes | Physical lines |
| --- | ---: | ---: | ---: |
| PHP library under `src/` | 474 | 2,222,460 | 69,689 |
| PHP worker under `runtime/` | 1 | 34,253 | 926 |
| Native C sources | 2 | 18,015 | 569 |
| Native build input `config.m4` | 1 | 303 | 6 |
| **Tracked production** | **478** | **2,275,031** | **71,190** |
| Composer ZIP package payload, including root files | 484 | 2,336,740 | — |
| Composer ZIP file | — | 682,037 | — |

The recorded ZIP SHA-256 is `a9329c96a393394a6912b07a41205cff0930447a52785f5858119e49b6e13d55`. Archive byte count and digest identify that hosted artifact. All 478 production files and `composer.json` match their exact Git blobs in the [published Source Audit](https://github.com/infocyph/Runwire/actions/runs/50218935602).

## Composer and runtime requirements

- Production declares PHP `^8.4`, `php-64bit` `^8.4` and `ext-filter`, with zero runtime library packages. PSR-4 maps `Infocyph\Runwire\` to `src/`. Composer enables optimized, authoritative classmaps. `runtime/executor-worker.php` is an explicitly launched worker entry point.
- Development additionally requires `ext-pcntl`, `ext-phar`, `ext-posix`, `ext-tokenizer`, PHPForge `dev-main@dev`, Nyholm PSR-7 and the PSR HTTP factory, message, server-handler and server-middleware packages. The hosted structural run resolved 141 development packages, including Pest 5.4.0, PHPStan 2.4.0, Psalm 7.44.0 and PHPProbe 1.3.1. The release source has no committed `composer.lock`; the run’s resolved manifest and lock checksum describe its actual environment.
- Composer suggestions cover event, OpenSSL, Swoole-family, PCNTL, POSIX, sockets, OPcache, zlib and optional PSR HTTP factory/message integration. Native activation and PTY require the separately built, optional `runwire_native` extension. PTY additionally uses the trusted helper. See [Composer metadata](../../composer.json) and [host requirements](../host-compatibility-3.0.rst).

## Autoload and OPcache reference

The [structural footprint artifact](https://github.com/infocyph/Runwire/actions/runs/50218034755/artifacts/17193751672) measured PHP 8.6.1 CLI on pre-merge SHA `887e5a671308513298610ae98a37f865627677a7`. The [pre-merge](https://github.com/infocyph/Runwire/actions/runs/50217855764) and [published](https://github.com/infocyph/Runwire/actions/runs/50218935602) Source Audit inventories have identical Git blobs for the 480 files under `src/`, `runtime/`, `native/`, `composer.json` and `benchmarks/opcache_footprint.php`. These structural measurements apply to the same measured source and dependency declaration. Runtime and resolved dependency versions are specific to the hosted measurement.

| Window | Runwire source files included | Runwire source files cached | Runwire script-cache bytes |
| --- | ---: | ---: | ---: |
| Composer bootstrap | 0 | 0 | 0 |
| Hosted request lifecycle | 43 | 43 | 449,224 |
| Coroutine request lifecycle | 64 | 64 | 801,816 |

The measured windows passed their functional assertions with CLI OPcache enabled. The same historical certification run failed its 4.1.1 A/A throughput comparison at −2.558% with the 2% regression budget, and skipped the A/B comparison. P00-07 requires its own 4.2 A/A and acceptance evidence. The footprint values do not establish throughput or release certification.
