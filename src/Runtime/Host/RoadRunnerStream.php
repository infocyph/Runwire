<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Host;

use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Owns one upstream RoadRunner stream-mode worker and its stop handshake.
 *
 * @internal
 */
final class RoadRunnerStream
{
    private ?object $http = null;

    private ?object $worker = null;

    public function __construct(
        private readonly object $baseWorker,
        private readonly object $baseHttp,
    ) {}

    public static function supported(object $worker, object $http): bool
    {
        return is_a($worker, self::hostClass('StreamWorkerInterface'))
            && $http::class === self::hostClass('Http', 'HttpWorker')
            && class_exists(self::hostClass('Message', 'Command', 'StreamStop'))
            && class_exists(self::hostClass('Payload'));
    }

    public function active(): bool
    {
        return $this->worker !== null;
    }

    /**
     * @param array<string, list<string>> $headers
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \ReflectionException
     * @throws \RuntimeException
     */
    public function respond(int $status, string $body, array $headers, bool $endOfStream): void
    {
        try {
            $worker = $this->worker ?? $this->begin();
            $this->acknowledgeStop($worker);
            $http = $this->http ?? throw new RuntimeException('RoadRunner stream HTTP worker is unavailable.');
            DynamicHostObject::method($http, 'respond')($status, $body, $headers, $endOfStream);
        } catch (Throwable $error) {
            $this->clear();

            throw $error;
        }
        if ($endOfStream) {
            $this->clear();
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \ReflectionException
     */
    private function acknowledgeStop(object $worker): void
    {
        if (DynamicHostObject::method($worker, 'getPayload')(self::hostClass('Message', 'Command', 'StreamStop')) === null) {
            return;
        }

        // The upstream generator adapter acknowledges the stop with an empty payload.
        $payload = new ReflectionClass(self::hostClass('Payload'))->newInstance('');
        DynamicHostObject::method($worker, 'respond')($payload);

        throw new CancelledException(CancellationReason::TRANSPORT_CANCELLED);
    }

    /**
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \ReflectionException
     * @throws \RuntimeException
     */
    private function begin(): object
    {
        $worker = DynamicHostObject::method($this->baseWorker, 'withStreamMode')();
        if (!is_object($worker)) {
            throw new RuntimeException('RoadRunner stream mode did not return a worker.');
        }

        $this->http = new ReflectionClass($this->baseHttp)->newInstance($worker);
        $this->worker = $worker;

        return $worker;
    }

    private function clear(): void
    {
        $this->http = null;
        $this->worker = null;
    }

    private static function hostClass(string ...$parts): string
    {
        return implode('\\', ['Spiral', 'RoadRunner', ...$parts]);
    }
}
