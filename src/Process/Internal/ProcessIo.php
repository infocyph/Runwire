<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\ProcessException;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Process\Enum\IoMode;
use Throwable;

/**
 * Owns the nonblocking pipe pump and its per-invocation byte budgets.
 *
 * @internal
 */
final class ProcessIo
{
    private const int IO_CHUNK_BYTES = 65_536;

    private int $outputAccepted = 0;

    private string $stdinBuffer = '';

    private int $streamAccepted = 0;

    private ?NativeTerminal $terminal = null;

    /** Creates the per-run pipe pump and its output budgets. */
    public function __construct(
        private readonly InputSource $input,
        public readonly OutputSink $stdout,
        public readonly OutputSink $stderr,
        private readonly int $limit,
        private readonly ?int $streamLimit,
        public ?int $lastActivityAt,
    ) {}

    /** @param array<int, resource> $pipes */
    public static function closePipe(array &$pipes, int $index): void
    {
        $pipe = $pipes[$index] ?? null;
        unset($pipes[$index]);
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }

    /**
     * Retire all independent descriptors, preserving the first close failure.
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    public static function closePipes(array &$pipes): void
    {
        $failure = null;
        foreach (array_keys($pipes) as $index) {
            try {
                self::closePipe($pipes, $index);
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Select native terminal reads and writes for the explicitly acquired invocation only. */
    public function attachTerminal(NativeTerminal $terminal): void
    {
        $this->terminal = $terminal;
    }

    /**
     * Check startup before delivering input/output, or discard status after cancellation wins.
     * @param array<int, resource> $pipes
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    public function checkTerminalStartup(array &$pipes, bool $verify): void
    {
        if (isset($pipes[3]) && (!$verify || $this->terminal?->startupComplete($pipes[3]) === true)) {
            self::closePipe($pipes, 3);
        }
    }

    /**
     * Discard pending stdin and close its pipe while leaving output pipes open.
     * @param array<int, resource> $pipes
     */
    public function closeInput(array &$pipes): void
    {
        $this->stdinBuffer = '';
        self::closePipe($pipes, 0);
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    public function pump(array &$pipes, int $micros): bool
    {
        if (isset($pipes[3])) {
            $read = [$pipes[3]];
            $write = [];
            $this->waitForIo($read, $write, $micros);

            return false;
        }
        $this->primeInput($this->input, $this->stdinBuffer, $pipes);
        [$read, $write, $inputResourceId] = $this->selectSets($pipes, $this->input, $this->stdinBuffer);
        $this->waitForIo($read, $write, $micros);
        $this->readInputResource($read, $inputResourceId, $this->input, $this->stdinBuffer);
        $this->writeInput($write, $pipes, $this->stdinBuffer, $this->input, $this->lastActivityAt);

        return $this->readOutputs($read, $pipes, $this->stdout, $this->stderr, $this->limit, $this->outputAccepted, $this->lastActivityAt, $this->streamLimit, $this->streamAccepted);
    }

    /**
     * Describe the next pipe wait without acquiring watchers.
     * @param array<int, resource> $pipes
     * @return array{read:list<resource>,write:list<resource>,micros:int}
     * @throws \Throwable
     */
    public function readiness(array $pipes, int $micros): array
    {
        if (isset($pipes[3])) {
            return ['read' => [$pipes[3]], 'write' => [], 'micros' => $micros];
        }
        if ($micros === 0 || (isset($pipes[0]) && $this->stdinBuffer === '' && !$this->input->isResource())) {
            return ['read' => [], 'write' => [], 'micros' => 0];
        }
        [$read, $write] = $this->selectSets($pipes, $this->input, $this->stdinBuffer);

        return ['read' => $read, 'write' => $write, 'micros' => $micros];
    }

    /**
     * Resize a live native terminal only; pipe processes never act as terminal substitutes.
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    public function resizeTerminal(array $pipes, int $rows, int $columns): void
    {
        if ($this->terminal === null || !isset($pipes[1])) {
            throw new ProcessException('No live native terminal is owned by this process.');
        }
        $this->terminal->resize($pipes[1], $rows, $columns);
    }

    /**
     * Suspend the caller on current pipe readiness, with a bounded status/deadline fallback.
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    public function waitInScope(CoroutineScope $scope, array $pipes, int $micros): void
    {
        $wait = $this->readiness($pipes, $micros);
        if ($wait['micros'] === 0) {
            $scope->yieldNow();

            return;
        }
        $scope->waitStreams($wait['read'], $wait['write'], $wait['micros'] / 1_000_000);
    }

    /** The producer may release an input handle between event-loop iterations. */
    private static function isOpenResource(mixed $resource): bool
    {
        return is_resource($resource);
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    private function consumeOutput(array &$pipes, int $index, OutputSink $sink, int $limit, int &$accepted, ?int &$lastActivityAt, ?int $streamLimit, int &$streamAccepted): bool
    {
        $chunk = $this->outputChunk($pipes[$index]);
        if ($chunk === null) {
            self::closePipe($pipes, $index);

            return false;
        }
        if ($chunk === '') {
            return false;
        }
        if ($lastActivityAt !== null) {
            $lastActivityAt = MonotonicTime::nowNanoseconds();
        }
        $length = strlen($chunk);
        if ($streamLimit !== null && ($sink->mode === IoMode::STREAM || $sink->mode === IoMode::CAPTURE_AND_STREAM)) {
            $streamAllowed = min($length, $streamLimit - $streamAccepted);
            $streamAccepted += $streamAllowed;
            if ($sink->mode === IoMode::STREAM) {
                $sink->consume($chunk, $streamAllowed);

                return $streamAllowed < $length;
            }

            $allowed = min($length, $limit - $accepted);
            $accepted += $allowed;
            $sink->consume($chunk, $allowed, $streamAllowed);

            return $allowed < $length || $streamAllowed < $length;
        }
        $allowed = min($length, $limit - $accepted);
        $accepted += $allowed;
        $sink->consume($chunk, $allowed);

        return $allowed < $length;
    }

    /**
     * @param resource $pipe
     * @throws \Throwable
     */
    private function outputChunk(mixed $pipe): ?string
    {
        if ($this->terminal !== null) {
            return $this->terminal->read($pipe, self::IO_CHUNK_BYTES);
        }
        $chunk = fread($pipe, self::IO_CHUNK_BYTES);
        if ($chunk === false) {
            throw new ProcessException('Unable to read child-process output.');
        }

        return $chunk === '' && feof($pipe) ? null : $chunk;
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function primeInput(InputSource $input, string &$buffer, array &$pipes): void
    {
        if (!isset($pipes[0]) || $buffer !== '' || $input->isResource()) {
            return;
        }
        $chunk = $input->pull(self::IO_CHUNK_BYTES);
        if ($chunk === null) {
            self::closePipe($pipes, 0);

            return;
        }
        $buffer = $chunk;
    }

    /**
     * @param array<array-key, resource> $read
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function readInputResource(array $read, ?int $inputResourceId, InputSource $input, string &$buffer): void
    {
        if ($inputResourceId === null || $buffer !== '') {
            return;
        }
        foreach ($read as $resource) {
            if (get_resource_id($resource) !== $inputResourceId) {
                continue;
            }
            $buffer = $input->pull(self::IO_CHUNK_BYTES) ?? '';

            return;
        }
    }

    /**
     * @param array<array-key, resource> $read
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    private function readOutputs(array $read, array &$pipes, OutputSink $stdout, OutputSink $stderr, int $limit, int &$accepted, ?int &$lastActivityAt, ?int $streamLimit, int &$streamAccepted): bool
    {
        $overflowed = false;
        foreach ([1 => $stdout, 2 => $stderr] as $index => $sink) {
            if (!isset($pipes[$index]) || !in_array($pipes[$index], $read, true)) {
                continue;
            }
            $exceeded = $this->consumeOutput($pipes, $index, $sink, $limit, $accepted, $lastActivityAt, $streamLimit, $streamAccepted);
            $overflowed = $overflowed || $exceeded;
        }

        return $overflowed;
    }

    /**
     * @param array<int, resource|closed-resource> $pipes
     * @return array{0: list<resource>, 1: list<resource>, 2: ?int}
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function selectSets(array $pipes, InputSource $input, string $stdinBuffer): array
    {
        $read = [];
        foreach ([1, 2] as $index) {
            if (isset($pipes[$index]) && is_resource($pipes[$index])) {
                $read[] = $pipes[$index];
            }
        }
        $inputResourceId = null;
        if (isset($pipes[0]) && $stdinBuffer === '' && $input->isResource()) {
            $resource = $input->resource();
            if (self::isOpenResource($resource)) {
                $read[] = $resource;
                $inputResourceId = get_resource_id($resource);
            }
        }
        $write = [];
        if (isset($pipes[0]) && $stdinBuffer !== '' && is_resource($pipes[0])) {
            $write[] = $pipes[0];
        }

        return [$read, $write, $inputResourceId];
    }

    /**
     * stream_select may change numeric keys in the by-reference arrays.
     *
     * @param array<array-key, resource> $read
     * @param array<array-key, resource> $write
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function waitForIo(array &$read, array &$write, int $micros): void
    {
        if ($read === [] && $write === []) {
            if ($micros > 0) {
                usleep($micros);
            }

            return;
        }
        $except = null;
        $seconds = intdiv($micros, 1_000_000);
        $remainingMicros = $micros % 1_000_000;
        $interrupted = false;
        set_error_handler(static function (int $severity, string $message) use (&$interrupted): bool {
            if ($severity !== E_WARNING) {
                return false;
            }
            if (!str_contains($message, 'Interrupted system call')) {
                throw new ProcessException('Unable to select child-process streams.');
            }
            $interrupted = true;

            return true;
        }, E_WARNING);

        try {
            $result = stream_select($read, $write, $except, $seconds, $remainingMicros);
        } finally {
            restore_error_handler();
        }
        if ($result === false) {
            if (!$interrupted) {
                throw new ProcessException('Unable to select child-process streams.');
            }
            $read = [];
            $write = [];
        }
    }

    /**
     * @param array<array-key, resource> $write
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    private function writeInput(array $write, array &$pipes, string &$buffer, InputSource $input, ?int &$lastActivityAt): void
    {
        if (!isset($pipes[0]) || !in_array($pipes[0], $write, true)) {
            if ($buffer === '' && $input->eof()) {
                self::closePipe($pipes, 0);
            }

            return;
        }
        $written = $this->terminal === null ? $input->write($pipes[0], $buffer) : $this->terminal->write($pipes[0], $buffer);
        if ($written === null) {
            self::closePipe($pipes, 0);
            $buffer = '';

            return;
        }
        if ($written > 0) {
            if ($lastActivityAt !== null) {
                $lastActivityAt = MonotonicTime::nowNanoseconds();
            }
            $buffer = substr($buffer, $written);
        }
        if ($buffer === '' && $input->eof()) {
            self::closePipe($pipes, 0);
        }
    }
}
