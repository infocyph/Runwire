<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Exception\ApplicationStartupException;
use Infocyph\Runwire\Exception\SupervisorException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Runtime\Enum\ApplicationStartupPhase;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use Throwable;

/**
 * Boots and terminates one forked worker child under supervisor control.
 */
final class WorkerChildRuntime
{
    public const int RECYCLE_EXIT_CODE = 75;

    public const int WARMUP_FAILURE_EXIT_CODE = 78;

    /**
     * Create a readiness channel and fork one child; only the parent returns.
     *
     * @param callable(resource): never $run
     * @return array{int, resource}
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    public static function fork(string $group, int $slot, callable $run): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new SupervisorException('Unable to create worker readiness channel.');
        }

        [$parentReady, $childReady] = $pair;
        if (!stream_set_blocking($parentReady, false)) {
            fclose($parentReady);
            fclose($childReady);

            throw new SupervisorException('Unable to configure worker readiness channel.');
        }

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($parentReady);
            fclose($childReady);

            throw new SupervisorException(sprintf('Unable to fork worker %s[%d].', $group, $slot));
        }
        if ($pid === 0) {
            fclose($parentReady);

            try {
                $run($childReady);
            } catch (Throwable $error) {
                self::terminateFailure(null, $error);
            }
        }

        fclose($childReady);

        return [$pid, $parentReady];
    }

    /** @param resource $readyStream */
    public static function run(
        WorkerGroup $group,
        int $slot,
        int $generation,
        mixed $readyStream,
    ): never {
        self::runConfigured($group, $slot, $generation, $readyStream, 0);
    }

    /** @param resource $readyStream */
    public static function runConfigured(
        WorkerGroup $group,
        int $slot,
        int $generation,
        mixed $readyStream,
        int $maxRssBytes,
    ): never {
        self::runWithResources($group, $slot, $generation, $readyStream, $maxRssBytes, 0.0);
    }

    /** @param resource $readyStream */
    public static function runWithResources(
        WorkerGroup $group,
        int $slot,
        int $generation,
        mixed $readyStream,
        int $maxRssBytes,
        float $heartbeatSeconds,
    ): never {
        $context = null;

        try {
            $context = new WorkerContext(
                group: $group->name,
                slot: $slot,
                generation: $generation,
                pid: posix_getpid(),
                parentPid: posix_getppid(),
                readyStream: $readyStream,
                recyclePolicy: $group->recyclePolicy,
                admissionPolicy: $group->admissionPolicy,
                role: $group->role,
            );
            $context->enableRssRecycle($maxRssBytes);
            $context->enableHeartbeat($heartbeatSeconds);
            $backgroundLoop = self::prepareBackgroundLoop($group, $context);
            self::installSignalHandlers($context);

            $group->privilegeDropPolicy->apply();
            if ($group->automaticReady) {
                $context->ready();
            }

            ($group->bootstrap)($context);
            self::runBackgroundLoop($backgroundLoop, $context);

            $exitCode = $context->recycling() ? self::RECYCLE_EXIT_CODE : 0;
            $context->close();
            self::terminate($exitCode);
        } catch (Throwable $error) {
            self::terminateFailure($context, $error);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private static function installSignalHandlers(WorkerContext $context): void
    {
        pcntl_async_signals(true);
        $stopHandler = static function () use ($context): void {
            $context->requestStop();
        };

        if (!pcntl_signal(SIGTERM, $stopHandler) || !pcntl_signal(SIGINT, $stopHandler)) {
            throw new SupervisorException('Unable to install worker stop signal handlers.');
        }
    }

    /**
     * Best-effort fatal diagnostics without exception messages, stack arguments or paths.
     */
    private static function logFailure(string $category, Throwable $error): void
    {
        try {
            for ($cause = $error, $depth = 0; $cause !== null && $depth < 3; $cause = $cause->getPrevious(), ++$depth) {
                // Anonymous class names append a NUL and their absolute source path.
                $type = explode("\0", $cause::class, 2)[0];
                $file = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($cause->getFile()));
                error_log(sprintf(
                    'Runwire worker %s: depth=%d type=%s file=%s line=%d',
                    $category,
                    $depth,
                    $type,
                    $file ?? 'unknown',
                    $cause->getLine(),
                ));
            }
        } catch (Throwable) {
            // A failing log sink cannot prevent classified process exit.
        }
    }

    /**
     * @throws \Throwable
     */
    private static function prepareBackgroundLoop(WorkerGroup $group, WorkerContext $context): ?SelectLoop
    {
        if (!$group->role->background()) {
            return null;
        }

        $loop = new SelectLoop();
        $context->attachLoop($loop, $group->shutdownTimeoutSeconds);

        return $loop;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private static function runBackgroundLoop(?SelectLoop $loop, WorkerContext $context): void
    {
        if ($loop === null) {
            return;
        }

        $loop->onReadable(
            $context->stopStream(),
            static function () use ($loop, $context): void {
                $context->consumeStopWake();
                if ($context->backgroundTaskCount() === 0) {
                    $loop->stop();
                }
            },
        );
        if (!$context->stopping() || $context->backgroundTaskCount() > 0) {
            $loop->run();
        }
    }

    private static function terminate(int $status): never
    {
        (\exit(...))($status);
    }

    /** Complete the fatal-exit path without losing its original classification. */
    private static function terminateFailure(?WorkerContext $context, Throwable $error): never
    {
        self::logFailure('fatal', $error);
        $warmupFailure = $error instanceof ApplicationStartupException
            && $error->phase === ApplicationStartupPhase::WARMUP;
        if ($warmupFailure) {
            try {
                $context?->reportWarmupFailure();
            } catch (Throwable $notificationFailure) {
                self::logFailure('warmup notification', $notificationFailure);
            }
        }

        try {
            $context?->close();
        } catch (Throwable $cleanupFailure) {
            self::logFailure('cleanup', $cleanupFailure);
        }

        self::terminate($warmupFailure ? self::WARMUP_FAILURE_EXIT_CODE : 70);
    }
}
