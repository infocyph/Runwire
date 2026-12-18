<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Fixtures;

final class FakeSwooleResponse
{
    /** @var list<string> */
    public array $chunks = [];

    public int $ends = 0;

    /** @var list<array{0: string, 1: string|list<string>}> */
    public array $headers = [];

    /** @var list<string> */
    public array $reasons = [];

    /** @var list<int> */
    public array $statuses = [];

    public int $writes = 0;

    public function __construct(
        private readonly bool $failEnd = false,
        private readonly ?int $failWriteAt = null,
    ) {}

    public function end(): bool
    {
        ++$this->ends;

        return !$this->failEnd;
    }

    /** @param string|list<string> $value */
    public function header(string $name, string|array $value): bool
    {
        $this->headers[] = [$name, $value];

        return true;
    }

    public function status(int $status, string $reason = ''): bool
    {
        $this->statuses[] = $status;
        $this->reasons[] = $reason;

        return true;
    }

    public function write(string $chunk): bool
    {
        ++$this->writes;
        if ($this->writes === $this->failWriteAt) {
            return false;
        }
        $this->chunks[] = $chunk;

        return true;
    }
}
