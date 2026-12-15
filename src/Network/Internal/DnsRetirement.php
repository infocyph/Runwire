<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\DnsResolverInterface;
use Throwable;

/** @internal Retains only rejected native ownership after logical DNS settlement. */
final class DnsRetirement
{
    /** @var list<int> */
    private array $handles = [];

    /** @var array<int,true> */
    private array $jobs = [];

    public function __construct(
        private readonly LoopInterface $loop,
        private readonly DnsResolverInterface $upstream,
    ) {}

    public function handles(?int ...$handles): ?Throwable
    {
        $pending = [];
        foreach ($handles as $handle) {
            if ($handle !== null) {
                $pending[] = $handle;
            }
        }
        $failure = ReadinessRegistration::cancel($this->loop, $pending);
        foreach ($pending as $handle) {
            $this->handles[] = $handle;
        }

        return $failure;
    }

    public function job(int $job): ?Throwable
    {
        if ($job === 0) {
            return null;
        }

        try {
            $this->upstream->cancel($job);
            unset($this->jobs[$job]);

            return null;
        } catch (Throwable $error) {
            $this->jobs[$job] = true;

            return $error;
        }
    }

    public function pending(): bool
    {
        return $this->handles !== [] || $this->jobs !== [];
    }

    /** @throws \Throwable */
    public function retry(): void
    {
        $failure = ReadinessRegistration::cancel($this->loop, $this->handles);
        foreach (array_keys($this->jobs) as $job) {
            $error = $this->job($job);
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
