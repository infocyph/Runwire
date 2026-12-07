<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Fixtures;

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Throwable;

/** Live-host qualification fixture; never loaded by the production runtime. */
final class HostDisconnectProbe
{
    /** @var array<string, bool|int|string|null> */
    private array $evidence = [];

    private int $completionCalls = 0;

    private int $terminalCalls = 0;

    public function __construct(private readonly bool $nativePhp) {}

    /**
     * @throws \Throwable
     */
    public function handle(HttpRequest $request, ResponseWriterInterface $writer): bool
    {
        if (str_ends_with($request->target, '?case=disconnect-evidence')) {
            $writer->start(200, Headers::fromArray(['content-type' => 'application/json']));
            $writer->end(json_encode($this->evidence, JSON_THROW_ON_ERROR));

            return true;
        }

        $control = str_ends_with($request->target, '?case=disconnect-control');
        if (!$control && !str_ends_with($request->target, '?case=disconnect-probe')) {
            return false;
        }

        $this->completionCalls = 0;
        $this->terminalCalls = 0;
        $this->evidence = [
            'case' => $control ? 'control' : 'disconnect',
            'pid' => (int) getmypid(),
            'completed' => false,
            'completion_calls' => 0,
            'chunks' => 0,
            'terminal' => 0,
            'first' => null,
            'second' => null,
            'end' => null,
            'abort_before' => null,
            'abort_after' => null,
            'abort_before_flush' => null,
            'reason' => null,
            'exception' => null,
        ];
        $writer->onTerminal(function (): void {
            $this->evidence['terminal'] = ++$this->terminalCalls;
        });
        $request->context->observeCompletion(function (): void {
            $this->evidence['completion_calls'] = ++$this->completionCalls;
            $this->evidence['completed'] = true;
        });

        try {
            $writer->start(200, Headers::fromArray([
                'content-type' => 'application/octet-stream',
                'cache-control' => 'no-transform',
            ]));
            $first = $writer->write('runwire-probe-start');
            $this->evidence['first'] = $first->state->value;
            if ($first->accepted()) {
                $this->evidence['chunks'] = 1;
                $this->writeRemaining($writer);
            }
            $this->evidence['end'] = $writer->end()->state->value;
            $request->context->cancellation->throwIfCancelled();
        } catch (Throwable $error) {
            $this->evidence['exception'] = $error::class;

            throw $error;
        } finally {
            $this->evidence['reason'] = $request->context->cancellation->reason()?->value;
            error_log('RUNWIRE_HOST_DISCONNECT ' . json_encode($this->evidence, JSON_THROW_ON_ERROR));
        }

        return true;
    }

    /**
     * @throws \Throwable
     */
    private function writeRemaining(ResponseWriterInterface $writer): void
    {
        if ($this->nativePhp) {
            flush();
            $this->evidence['abort_before'] = connection_aborted();
        }

        $count = $this->nativePhp ? 2 : 20;
        for ($index = 1; $index < $count; ++$index) {
            $loop = new SelectLoop();
            $loop->delay($this->nativePhp ? 2.0 : 0.1, $loop->stop(...));
            $loop->run();
            $result = $writer->write('runwire-probe-end');
            $this->evidence['second'] = $result->state->value;
            if (!$result->accepted()) {
                break;
            }

            $this->evidence['chunks'] = $index + 1;
        }

        if ($this->nativePhp) {
            $this->evidence['abort_before_flush'] = connection_aborted();
            $this->evidence['abort_after'] = connection_aborted();
        }
    }
}
