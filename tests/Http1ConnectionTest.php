<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http1\Http1Connection;
use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\Http1\Http1ResponseWriter;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;

/**
 * @return array{resource, resource}
 * @throws \Throwable
 */
function runwireHttpPair(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    if (!isset($pair[0], $pair[1])) {
        throw new \RuntimeException('Unable to create a complete test socket pair.');
    }

    return [$pair[0], $pair[1]];
}

/**
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 * @throws \RuntimeException
 * @throws \LogicException
 * @throws \Throwable
 */
function runwireHttpExchange(string $wire, callable $handler, ?Http1Limits $limits = null): string
{
    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    new Http1Connection($loop, $connection, $limits ?? new Http1Limits(), $handler);
    fwrite($client, $wire);
    $loop->delay(0.3, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();
    stream_set_blocking($client, false);
    $response = stream_get_contents($client);
    fclose($client);
    if (!is_string($response)) {
        throw new \RuntimeException('Unable to read the HTTP/1 response fixture.');
    }

    return $response;
}

it('serves a bounded HTTP/1.1 request through the version-neutral transport contract', function (): void {
    $response = runwireHttpExchange(
        "GET /hello?x=1 HTTP/1.1\r\nHost: example.test\r\nConnection: close\r\n\r\n",
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->method)->toBe('GET')
                ->and($request->target)->toBe('/hello?x=1')
                ->and($request->headers->first('host'))->toBe('example.test')
                ->and($request->version->value)->toBe('1.1');
            $writer->end('ok');
        },
    );

    expect($response)->toStartWith("HTTP/1.1 200 OK\r\n")
        ->and($response)->toEndWith("\r\n\r\nok");
});

it('streams fixed and chunked request bodies without exposing framing to the handler', function (): void {
    $fixed = '';
    $response = runwireHttpExchange(
        "POST /fixed HTTP/1.1\r\nHost: x\r\nContent-Length: 11\r\nConnection: close\r\n\r\nhello world",
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$fixed): void {
            $request->body->onData(static function ($body) use (&$fixed): void { $fixed .= $body->read(); });
            $request->body->onEnd(static function () use ($writer): void {
                $writer->end('fixed-ok');
            });
        },
    );

    $chunked = '';
    $trailer = null;
    $chunkedResponse = runwireHttpExchange(
        "POST /chunked HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nhello\r\n6\r\n world\r\n0\r\nX-End: yes\r\n\r\n",
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$chunked, &$trailer): void {
            $request->body->onData(static function ($body) use (&$chunked): void { $chunked .= $body->read(); });
            $request->body->onEnd(static function ($body) use (&$trailer, $writer): void {
                $trailer = $body->trailers()?->first('x-end');
                $writer->end('chunked-ok');
            });
        },
    );

    expect($fixed)->toBe('hello world')
        ->and($response)->toEndWith("\r\n\r\nfixed-ok")
        ->and($chunked)->toBe('hello world')
        ->and($trailer)->toBe('yes')
        ->and($chunkedResponse)->toEndWith("\r\n\r\nchunked-ok");
});

it('rejects request-smuggling framing before application dispatch', function (): void {
    $called = false;
    $response = runwireHttpExchange(
        "POST /bad HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\nTransfer-Encoding: chunked\r\n\r\n",
        static function () use (&$called): void { $called = true; },
    );

    expect($called)->toBeFalse()
        ->and($response)->toStartWith('HTTP/1.1 400 Bad Request');
});

it('continues parsing already-buffered input after exhausting the parser step budget', function (): void {
    $response = runwireHttpExchange(
        "GET /budget HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n",
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->target)->toBe('/budget');
            $writer->end('ok');
        },
        new Http1Limits(maxParserStepsPerTick: 1),
    );

    expect($response)->toStartWith('HTTP/1.1 200 OK')
        ->and($response)->toEndWith("\r\n\r\nok");
});

it('rejects empty Transfer-Encoding fields before application dispatch', function (string $transferEncoding): void {
    $called = false;
    $response = runwireHttpExchange(
        "POST /bad HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nTransfer-Encoding: {$transferEncoding}\r\nConnection: close\r\n\r\nx",
        static function () use (&$called): void {
            $called = true;
        },
    );

    expect($called)->toBeFalse()
        ->and($response)->toStartWith('HTTP/1.1 400 Bad Request');
})->with([
    'empty' => '',
    'whitespace' => '   ',
    'comma-only' => ' , ',
]);

it('preserves pipelined response order and enforces the keep-alive ceiling', function (): void {
    $count = 0;
    $response = runwireHttpExchange(
        "GET /1 HTTP/1.1\r\nHost: x\r\n\r\nGET /2 HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n",
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$count): void {
            ++$count;
            $writer->end($request->target);
        },
    );

    expect($count)->toBe(2)
        ->and(substr_count($response, 'HTTP/1.1 200 OK'))->toBe(2)
        ->and($response)->toContain("\r\n\r\n/1HTTP/1.1 200 OK")
        ->and($response)->toEndWith("\r\n\r\n/2");
});

it('handles fully fragmented chunked input', function (): void {
    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server, new ConnectionLimits(
        readChunkBytes: 1,
        maxReadBytesPerTick: 32,
        receiveLowWatermarkBytes: 64,
        receiveHighWatermarkBytes: 128,
        maxReceiveBufferBytes: 256,
        sendLowWatermarkBytes: 64,
        sendHighWatermarkBytes: 128,
        maxSendBufferBytes: 16_384,
        maxWriteBytesPerTick: 64,
    ));
    $body = '';
    new Http1Connection($loop, $connection, new Http1Limits(), static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$body): void {
        $request->body->onData(static function ($stream) use (&$body): void { $body .= $stream->read(); });
        $request->body->onEnd(static function () use ($writer): void {
            $writer->end('ok');
        });
    });

    fwrite($client, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n3\r\nabc\r\n2\r\nde\r\n0\r\n\r\n");
    $loop->delay(1.0, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();
    stream_set_blocking($client, false);
    $response = stream_get_contents($client);
    fclose($client);

    expect($body)->toBe('abcde')->and($response)->toEndWith("\r\n\r\nok");
});

it('rejects malformed framing, fragments in request targets and premature EOF', function (): void {
    foreach ([
        "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip, chunked\r\n\r\n",
        "GET / HTTP/1.1\r\nHost: x\r\n X: folded\r\n\r\n",
        "GET /bad#fragment HTTP/1.1\r\nHost: x\r\n\r\n",
    ] as $wire) {
        expect(runwireHttpExchange($wire, static function (): void {}))->toStartWith('HTTP/1.1 400 Bad Request');
    }

    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    new Http1Connection($loop, $connection, new Http1Limits(), static function (HttpRequest $request): void {
        $request->body->onData(static function ($body): void {
            $body->read();
        });
    });
    fwrite($client, "POST /short HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n\r\nab");
    stream_socket_shutdown($client, STREAM_SHUT_WR);
    $loop->delay(0.3, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();
    stream_set_blocking($client, false);
    $response = stream_get_contents($client);
    fclose($client);

    expect($response)->toStartWith('HTTP/1.1 400 Bad Request');
});

it('rejects invalid request-target forms and conflicting authorities', function (): void {
    foreach ([
        "GET * HTTP/1.1\r\nHost: example.test\r\n\r\n",
        "CONNECT /not-authority HTTP/1.1\r\nHost: example.test\r\n\r\n",
        "POST example.test:443 HTTP/1.1\r\nHost: example.test\r\n\r\n",
        "GET http://example.test/path HTTP/1.1\r\nHost: other.test\r\n\r\n",
        "GET / HTTP/1.1\r\nHost: bad host\r\n\r\n",
    ] as $wire) {
        expect(runwireHttpExchange($wire, static function (): void {}))
            ->toStartWith('HTTP/1.1 400 Bad Request');
    }
});

it('accepts valid OPTIONS asterisk CONNECT and absolute request targets', function (): void {
    foreach ([
        "OPTIONS * HTTP/1.1\r\nHost: example.test\r\nConnection: close\r\n\r\n",
        "CONNECT example.test:443 HTTP/1.1\r\nHost: example.test:443\r\nConnection: close\r\n\r\n",
        "GET https://example.test:443/path HTTP/1.1\r\nHost: example.test\r\nConnection: close\r\n\r\n",
    ] as $wire) {
        expect(runwireHttpExchange(
            $wire,
            static fn(HttpRequest $request, ResponseWriterInterface $writer) => $writer->end($request->target),
        ))->toStartWith('HTTP/1.1 200 OK');
    }
});

it('suppresses HTTP 205 response content', function (): void {
    $response = runwireHttpExchange(
        "GET /reset HTTP/1.1\r\nHost: example.test\r\nConnection: close\r\n\r\n",
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->target)->toBe('/reset');
            $writer->start(205, Headers::fromArray(['content-length' => '0']));
            $writer->end('hidden');
        },
    );

    expect($response)->toStartWith('HTTP/1.1 205 Reset Content')
        ->and($response)->not->toContain('hidden');
});

it('emits 100 Continue before the final response', function (): void {
    $response = runwireHttpExchange(
        "POST /continue HTTP/1.1\r\nHost: x\r\nExpect: 100-continue\r\nContent-Length: 4\r\nConnection: close\r\n\r\ntest",
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $request->body->onData(static function ($body): void {
                $body->read();
            });
            $request->body->onEnd(static function () use ($writer): void {
                $writer->end('ok');
            });
        },
    );

    expect($response)->toStartWith("HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\n")
        ->and($response)->toEndWith("\r\n\r\nok");
});

it('enforces declared response Content-Length', function (): void {
    expect(fn () => runwireHttpExchange(
        "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n",
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->target)->toBe('/');
            $writer->start(200, new Headers([new HeaderField('Content-Length', '2')]));
            $writer->end('abc');
        },
    ))->toThrow(LogicException::class);
});


it('expires a silent HTTP/1 connection from construction time', function (): void {
    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    new Http1Connection(
        $loop,
        $connection,
        new Http1Limits(headerTimeoutSeconds: 0.02),
        static function (): void {
            throw new RuntimeException('Silent connection must not dispatch.');
        },
    );

    $loop->delay(0.08, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();
    stream_set_blocking($client, false);
    $response = stream_get_contents($client);
    fclose($client);

    expect($response)->toStartWith('HTTP/1.1 408 Request Timeout');
});

it('re-arms the HTTP/1 header deadline while waiting for the next keep-alive request', function (): void {
    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    new Http1Connection(
        $loop,
        $connection,
        new Http1Limits(headerTimeoutSeconds: 0.03),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->target)->toBe('/first');
            $writer->end('ok');
        },
    );

    fwrite($client, "GET /first HTTP/1.1\r\nHost: x\r\n\r\n");
    $loop->delay(0.12, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();
    stream_set_blocking($client, false);
    $response = stream_get_contents($client);
    fclose($client);

    expect($response)->toContain('HTTP/1.1 200 OK')
        ->and($response)->toContain('HTTP/1.1 408 Request Timeout');
});


it('coalesces implicit bounded responses without delaying explicit start output', function (): void {
    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $writer = new Http1ResponseWriter(
        $connection,
        new Http1Limits(),
        'GET',
        true,
        static function (): void {},
    );

    $result = $writer->end('ok');
    stream_set_blocking($client, false);
    $wire = stream_get_contents($client);

    expect($result->accepted())->toBeTrue()
        ->and($writer->isStarted())->toBeTrue()
        ->and($writer->isEnded())->toBeTrue()
        ->and($wire)->toBe("HTTP/1.1 200 OK\r\ncontent-length: 2\r\n\r\nok");

    $connection->abort();
    fclose($client);

    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $writer = new Http1ResponseWriter(
        $connection,
        new Http1Limits(),
        'GET',
        true,
        static function (): void {},
    );

    $writer->start(200, Headers::fromArray(['content-length' => '2']));
    stream_set_blocking($client, false);
    $head = stream_get_contents($client);
    $writer->end('ok');
    $body = stream_get_contents($client);

    expect($head)->toBe("HTTP/1.1 200 OK\r\ncontent-length: 2\r\n\r\n")
        ->and($body)->toBe('ok');

    $connection->abort();
    fclose($client);
});

it('preserves HEAD semantics and falls back when a coalesced write exceeds the send bound', function (): void {
    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $writer = new Http1ResponseWriter(
        $connection,
        new Http1Limits(),
        'HEAD',
        false,
        static function (): void {},
    );

    $writer->end('hidden');
    stream_set_blocking($client, false);
    $wire = stream_get_contents($client);

    expect($wire)->toBe(
        "HTTP/1.1 200 OK\r\ncontent-length: 6\r\nconnection: close\r\n\r\n",
    );

    $connection->abort();
    fclose($client);

    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection(
        $loop,
        $server,
        new ConnectionLimits(
            sendLowWatermarkBytes: 16,
            sendHighWatermarkBytes: 32,
            maxSendBufferBytes: 64,
            maxWriteBytesPerTick: 64,
        ),
    );
    $writer = new Http1ResponseWriter(
        $connection,
        new Http1Limits(),
        'GET',
        true,
        static function (): void {},
    );
    $body = str_repeat('x', 32);

    expect($writer->end($body)->accepted())->toBeTrue()
        ->and($connection->rejectedWrites())->toBe(0);
    stream_set_blocking($client, false);
    $wire = stream_get_contents($client);

    expect($wire)->toBe("HTTP/1.1 200 OK\r\ncontent-length: 32\r\n\r\n" . $body);

    $connection->abort();
    fclose($client);
});

it('accepts an exact-limit request line with fragmented CRLF and rejects a longer line', function (bool $tooLong): void {
    [$server, $client] = runwireHttpPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $line = 'GET /boundary HTTP/1.1';
    $requests = 0;
    new Http1Connection(
        $loop,
        $connection,
        new Http1Limits(maxRequestLineBytes: strlen($line)),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$requests): void {
            expect($request->target)->toBe('/boundary');
            ++$requests;
            $writer->end('ok');
        },
    );

    try {
        fwrite($client, $line . ($tooLong ? 'X' : '') . "\r");
        $loop->delay(0.01, $loop->stop(...));
        $loop->run();
        expect($requests)->toBe(0);
        if (!$tooLong) {
            fwrite($client, "\nHost: x\r\nConnection: close\r\n\r\n");
        }
        $loop->delay(0.1, $loop->stop(...));
        $loop->run();
        stream_set_blocking($client, false);
        $response = stream_get_contents($client);
        expect($requests)->toBe($tooLong ? 0 : 1)
            ->and($response)->toStartWith($tooLong ? 'HTTP/1.1 414' : 'HTTP/1.1 200');
    } finally {
        $connection->abort();
        fclose($client);
    }
})->with([false, true]);

it('rejects ambiguous transfer coding fields without dispatching either request', function (string $fields): void {
    $calls = 0;
    $response = runwireHttpExchange(
        "POST / HTTP/1.1\r\nHost: x\r\n{$fields}\r\n0\r\n\r\nGET /next HTTP/1.1\r\nHost: x\r\n\r\n",
        static function () use (&$calls): void {
            ++$calls;
        },
    );
    expect($calls)->toBe(0)
        ->and($response)->toStartWith('HTTP/1.1 400 Bad Request')
        ->and(substr_count($response, 'HTTP/1.1 '))->toBe(1);
})->with([
    'empty coding' => "Transfer-Encoding: \r\n",
    'leading empty coding' => "Transfer-Encoding: ,chunked\r\n",
    'trailing empty coding' => "Transfer-Encoding: chunked,\r\n",
    'duplicate field with empty value' => "Transfer-Encoding: chunked\r\nTransfer-Encoding: \r\n",
    'duplicate coding' => "Transfer-Encoding: chunked, chunked\r\n",
]);

it('treats request method names as case-sensitive for special target forms', function (): void {
    foreach (["options * HTTP/1.1", "connect x:443 HTTP/1.1"] as $line) {
        expect(runwireHttpExchange("{$line}\r\nHost: x:443\r\n\r\n", static function (): void {}))
            ->toStartWith('HTTP/1.1 400 Bad Request');
    }
    $response = runwireHttpExchange(
        "connect /custom HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n",
        static fn (HttpRequest $request, ResponseWriterInterface $writer) => $writer->end($request->method),
    );
    expect($response)->toEndWith("\r\n\r\nconnect");
});

it('writes native HTTP/1 informational responses without starting the final head', function (): void {
    $response = runwireHttpExchange(
        "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n",
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->method)->toBe('GET');
            \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Http\InformationalResponseWriterInterface::class, $writer);
            expect($writer->informational(103, Headers::fromArray(['link' => '</style.css>; rel=preload']))->accepted())->toBeTrue()
                ->and($writer->isStarted())->toBeFalse();
            expect(fn() => $writer->informational(101))->toThrow(RuntimeException::class);
            expect($writer->end('ok')->accepted())->toBeTrue();
        },
    );
    expect($response)->toStartWith("HTTP/1.1 103 Early Hints\r\nlink: </style.css>; rel=preload\r\n\r\nHTTP/1.1 200 OK\r\n")
        ->and($response)->toEndWith("\r\n\r\nok");
});

it('preserves ordered duplicate request trailers and refuses late security or framing fields', function (): void {
    $values = [];
    $handler = static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$values): void {
        expect($request->body->trailers())->toBeNull();
        $request->body->onData(static function ($body): void { $body->read(); });
        $request->body->onEnd(static function ($body) use (&$values, $writer): void {
            $values[] = $body->trailers()?->all('x-proof');
            $writer->end('finished');
        });
    };
    $prefix = "POST /upload HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n1\r\na\r\n0\r\n";
    expect(runwireHttpExchange($prefix . "X-Proof: first\r\nX-Proof: second\r\n\r\n", $handler))->toEndWith('finished')
        ->and($values)->toBe([['first', 'second']]);
    expect(runwireHttpExchange($prefix . "Authorization: late\r\n\r\n", $handler))->toStartWith('HTTP/1.1 400')
        ->and($values)->toBe([['first', 'second']]);
});

it('preserves bounded incremental fixed and chunked upload progress across many parser turns', function (bool $chunked): void {
    $payload = str_repeat("x\0y\xff", 8_192);
    $wire = $chunked
        ? "Transfer-Encoding: chunked\r\nConnection: close\r\n\r\n" . dechex(strlen($payload)) . "\r\n" . $payload . "\r\n0\r\n\r\n"
        : "Content-Length: " . strlen($payload) . "\r\nConnection: close\r\n\r\n" . $payload;
    $received = '';
    $response = runwireHttpExchange(
        "POST /body HTTP/1.1\r\nHost: x\r\n" . $wire,
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$received): void {
            $request->body->onData(static function ($body) use (&$received): void {
                expect($body->bufferedBytes())->toBeLessThanOrEqual(1_024);
                $received .= $body->read();
            });
            $request->body->onEnd(static function () use ($writer): void {
                $writer->end('ok');
            });
        },
        new Http1Limits(
            bodyLowWatermarkBytes: 128,
            bodyHighWatermarkBytes: 512,
            maxPendingBodyBytes: 1_024,
            maxParserStepsPerTick: 2,
        ),
    );

    expect($received)->toBe($payload)
        ->and($response)->toEndWith("\r\n\r\nok");
})->with([false, true]);

it('rejects malformed chunk extensions before exposing the chunk to a handler', function (string $line): void {
    $wire = "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
    $received = '';
    $response = runwireHttpExchange($wire . $line . "\r\nX\r\n0\r\n\r\n", static function (HttpRequest $request) use (&$received): void {
        $request->body->onData(static function ($body) use (&$received): void {
            $received .= $body->read();
        });
    });
    expect($response)->toStartWith('HTTP/1.1 400')->and($received)->toBe('');
})->with(['1;', '1;key=', '1;key="unterminated', '1;key="a"tail']);
