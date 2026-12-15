<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\FrankenPhpOptions;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Enum\FrankenPhpMode;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Tests\Fixtures\HostDisconnectProbe;
use Infocyph\Runwire\Tests\Fixtures\HostResourceProbe;
use RuntimeException;

$autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    // The live-host fixture is also mounted independently at /app/public.
    $autoload = '/runwire/vendor/autoload.php';
}
if (!is_file($autoload)) {
    throw new RuntimeException('Runwire autoloader is unavailable for the live FrankenPHP fixture.');
}
require $autoload;
$disconnectProbe = new HostDisconnectProbe(true);
$resourceProbe = new HostResourceProbe();

// Intentionally one real FrankenPHP worker: a fresh PHP request process would
// reset this counter to one, making lost persistent-worker ownership visible.
$handled = 0;
$cleaned = 0;
Runtime::create(new RuntimeOptions(
    driver: RuntimeDriver::FRANKENPHP,
    frankenPhp: new FrankenPhpOptions(mode: FrankenPhpMode::WORKER),
))->serve(
    static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$handled, &$cleaned, $disconnectProbe, $resourceProbe): void {
        if ($disconnectProbe->handle($request, $writer) || $resourceProbe->handle($request, $writer)) {
            return;
        }
        if (str_ends_with($request->target, '?case=header-fidelity')) {
            $writer->start(200, Headers::fromArray([
                'content-length' => '2',
                'set-cookie' => ['first=one; Path=/', 'second=two; Path=/'],
                'x-runwire-repeat' => ['one', 'two'],
                'x-cookie-observed' => $request->headers->first('cookie') ?? '',
            ]));
            $writer->end('ok');

            return;
        }
        ++$handled;
        $fresh = !$request->context->completed() && !$request->context->cancelled()
            && !$request->context->hasAttribute('host-fixture');
        $request->context->setAttribute('host-fixture', $handled);
        $payload = json_encode([
            'method' => $request->method,
            'target' => $request->target,
            'pid' => getmypid(),
            'sequence' => $handled,
            'request_id' => $request->context->requestId,
            'fresh_context' => $fresh,
            'prior_cleanup' => $cleaned,
        ], JSON_THROW_ON_ERROR);
        $writer->start(200, Headers::fromArray([
            'content-type' => 'application/json',
            'content-length' => (string) strlen($payload),
        ]));
        $writer->end($payload);
    },
    static function () use (&$cleaned): void {
        ++$cleaned;
    },
);
