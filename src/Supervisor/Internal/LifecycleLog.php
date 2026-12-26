<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Internal\StreamWriter;
use Infocyph\Runwire\Supervisor\Enum\SupervisorEventType;
use Infocyph\Runwire\Supervisor\SupervisorEvent;
use InvalidArgumentException;
use SplQueue;

/** Buffers native supervisor lifecycle records for a borrowed nonblocking stream. @internal */
final class LifecycleLog
{
    private const int BATCH_SIZE = 16;

    private const int CAPACITY = 256;

    /** @var SplQueue<SupervisorEvent> */
    private readonly SplQueue $events;

    private int $dropped = 0;

    private string $partial = '';

    private bool $retired = false;

    private ?int $timer = null;

    /** @throws \InvalidArgumentException */
    public function __construct(
        private readonly mixed $stream,
        private readonly LoopInterface $loop,
        private readonly string $runtimeId,
    ) {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('Lifecycle logging requires a writable nonblocking pipe or socket stream.');
        }

        $metadata = stream_get_meta_data($stream);
        $type = (fstat($stream)['mode'] ?? 0) & 0o170000;
        if (!self::nonblocking($metadata) || !in_array($metadata['stream_type'], ['STDIO', 'unix_socket', 'generic_socket'], true)
            || !in_array($type, [0o010000, 0o140000], true)
            || (str_starts_with($metadata['mode'], 'r') && !str_contains($metadata['mode'], '+'))) {
            throw new InvalidArgumentException('Lifecycle logging requires a writable nonblocking pipe or socket stream.');
        }

        $this->events = new SplQueue();
    }

    /** Return the number of lifecycle records discarded so far. */
    public function dropped(): int
    {
        return $this->dropped;
    }

    /** Retire the timer and make one final bounded write attempt. */
    public function finish(): void
    {
        try {
            if ($this->timer !== null) {
                $this->loop->cancel($this->timer);
                $this->timer = null;
            }
            $this->flush();
        } finally {
            $this->retire();
        }
    }

    /** Queue lifecycle events and schedule bounded drains on the supervisor loop. */
    public function start(LifecycleEmitter $emitter): void
    {
        $this->timer = $this->loop->repeat(0.05, $this->flush(...));
        $emitter->listenFirst($this->record(...));
    }

    /** @param array<string, mixed> $metadata */
    private static function nonblocking(array $metadata): bool
    {
        return ($metadata['blocked'] ?? null) === false;
    }

    private function encode(SupervisorEvent $event): string|false
    {
        $line = json_encode(array_filter([
            'version' => 1,
            'runtime_id' => $this->runtimeId,
            'event' => $event->type->value,
            'at_monotonic' => $event->atMonotonic,
            'group' => $event->group,
            'slot' => $event->slot,
            'pid' => $event->pid,
            'generation' => $event->generation,
            'state' => $event->state?->value,
            'restart_count' => $event->restartCount,
            'exit_code' => $event->exitCode,
            'term_signal' => $event->termSignal,
            'expected' => $event->expected,
            'restart_delay_seconds' => $event->restartDelaySeconds,
            'replaces_pid' => $event->replacesPid,
            'shutdown_reason' => $event->shutdownReason?->value,
            'exit_reason' => $event->exitReason?->value,
        ], static fn(mixed $value): bool => $value !== null), JSON_INVALID_UTF8_SUBSTITUTE);

        return $line === false ? false : $line . "\n";
    }

    private function flush(): void
    {
        $batch = min(self::BATCH_SIZE, $this->events->count());
        if ($batch === 0) {
            return;
        }
        $stream = $this->stream;
        if (!is_resource($stream) || !self::nonblocking(stream_get_meta_data($stream))) {
            $this->retire();

            return;
        }

        for ($index = 0; $index < $batch; ++$index) {
            if (!$this->writeHead($stream)) {
                break;
            }
        }
    }

    private function record(SupervisorEvent $event): void
    {
        if ($event->type === SupervisorEventType::REQUEST_DEADLINE_EXCEEDED) {
            return;
        }
        if ($this->retired || $this->events->count() >= self::CAPACITY) {
            ++$this->dropped;

            return;
        }
        $this->events->enqueue($event);
    }

    private function retire(): void
    {
        $this->retired = true;
        $this->dropped += $this->events->count();
        while (!$this->events->isEmpty()) {
            $this->events->dequeue();
        }
        $this->partial = '';
    }

    /** @param resource $stream */
    private function writeHead(mixed $stream): bool
    {
        $line = $this->partial === '' ? $this->encode($this->events->bottom()) : $this->partial;
        if ($line === false) {
            $this->events->dequeue();
            ++$this->dropped;

            return true;
        }
        $written = StreamWriter::write($stream, $line);
        if ($written === false) {
            $this->retire();

            return false;
        }
        if ($written < strlen($line)) {
            $this->partial = substr($line, $written);

            return false;
        }
        $this->partial = '';
        $this->events->dequeue();

        return true;
    }
}
