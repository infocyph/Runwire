<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Support;

use Infocyph\Runwire\Http\Client\ClientBodySourceInterface;
use Infocyph\Runwire\Http\Headers;

/** Independent reference payload larger than either initial H2 flow-control window. */
final class ReferenceUploadSource implements ClientBodySourceInterface
{
    private int $remaining = 131_072;

    #[\Override]
    public function eof(): bool
    {
        return $this->remaining === 0;
    }

    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        $length = min($this->remaining, $maxBytes);
        $this->remaining -= $length;

        return str_repeat('u', $length);
    }

    /** @throws \InvalidArgumentException */
    #[\Override]
    public function trailers(): Headers
    {
        return Headers::fromArray(['x-upload-complete' => 'yes']);
    }
}
