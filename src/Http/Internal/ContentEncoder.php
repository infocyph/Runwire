<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

/** @internal Incremental encoding shared by HTTP writers and upload sources. */
interface ContentEncoder
{
    public const int MAX_INPUT_SLICE = 4096;

    /** Release the native encoder and its reservation. */
    public function close(): void;

    /** Produce the next bounded wire slice, including the final marker when requested. */
    public function push(string $input, bool $final = false): string;
}
