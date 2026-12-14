<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use RuntimeException;

/** @internal Explicitly retryable transient network failure, never a policy or protocol rejection. */
final class TransientTransportException extends RuntimeException {}
