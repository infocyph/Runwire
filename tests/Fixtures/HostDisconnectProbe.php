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

        $this->evidence = [
            'case' => $control ? 'control' : 'disconnect',
            'pid' => (int) getmypid(),
            'completed' => false,
            'first' => null,
            'second' => null,
            'end' => null,
            'abort_before' => null,
            'abort_after' => null,
            'abort_before_flush' => null,
            'reason' => null,
            'exception' => null,
        ];
        $request->context->observeCompletion(function (): void {
            $this->evidence['completed'] = true;
        });

        $previous = $this->nativePhp ? ignore_user_abort(true) : null;
        try {
            $writer->start(200, Headers::fromArray([
                'content-type' => 'application/octet-stream',
                'cache-control' => 'no-transform',
            ]));
            $this->evidence['first'] = $writer->write('runwire-probe-start')->state->value;
            if ($this->nativePhp) {
                flush();
                $this->evidence['abort_before'] = connection_aborted();
            }
            $loop = new SelectLoop();
            $loop->delay(2.0, $loop->stop(...));
            $loop->run();
            $this->evidence['second'] = $writer->write('runwire-probe-end')->state->value;
            if ($this->nativePhp) {
                $this->evidence['abort_before_flush'] = connection_aborted();
                flush();
                $this->evidence['abort_after'] = connection_aborted();
            }
            $this->evidence['end'] = $writer->end()->state->value;
        } catch (Throwable $error) {
            $this->evidence['exception'] = $error::class;

            throw $error;
        } finally {
            $this->evidence['reason'] = $request->context->cancellation->reason()?->value;
            if ($previous !== null) {
                ignore_user_abort($previous !== 0);
            }
            error_log('RUNWIRE_HOST_DISCONNECT ' . json_encode($this->evidence, JSON_THROW_ON_ERROR));
        }

        return true;
    }
}
