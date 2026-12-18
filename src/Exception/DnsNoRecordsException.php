<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Exception;

use RuntimeException;

/** Explicit upstream-confirmed no-address result; not a transient resolver failure. */
final class DnsNoRecordsException extends RuntimeException {}
