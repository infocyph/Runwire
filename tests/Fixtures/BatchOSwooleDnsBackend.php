<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Fixtures;

use Closure;
use Infocyph\Runwire\Network\Internal\SwooleDnsBackendInterface;

final class BatchOSwooleDnsBackend implements SwooleDnsBackendInterface
{
    /** @var array<int,list<string>|false> */
    public array $answers = [STREAM_PF_INET => ['127.0.0.1', '127.0.0.1'], STREAM_PF_INET6 => ['::1']];

    /** @var list<int> */
    public array $families = [];

    public ?Closure $beforeLookup = null;

    public bool $hold = false;

    public bool $reject = false;

    /** @var list<Closure> */
    private array $pending = [];

    #[\Override]
    public function addresses(string $host, int $family): array|false
    {
        \PHPUnit\Framework\Assert::assertSame('localhost', $host);
        $this->families[] = $family;
        if ($this->beforeLookup !== null) {
            ($this->beforeLookup)();
        }

        return $this->answers[$family] ?? false;
    }

    public function release(): void
    {
        $callbacks = $this->pending;
        $this->pending = [];
        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    #[\Override]
    public function start(Closure $callback): bool
    {
        if ($this->reject) {
            return false;
        }
        if ($this->hold) {
            $this->pending[] = $callback;
        } else {
            $callback();
        }

        return true;
    }
}
