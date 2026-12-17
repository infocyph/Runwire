<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Client\Internal\ClientPullResponse;
use Infocyph\Runwire\Network\DialOptions;
use InvalidArgumentException;
use Throwable;

/** Coroutine-owned pull exchange using the same H1/H2 dispatch and pool owners. */
final readonly class ClientPullExchange implements ClientExchangeInterface
{
    /**
     * Bind an explicit scope, existing dispatcher and optional fixed dial policy.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private CoroutineScope $scope,
        private HttpOutboundDispatcher|PooledHttpDispatcher|HttpSessionManager $dispatcher,
        private ?DialOptions $options = null,
        private string $tenant = '',
    ) {
        if ($dispatcher instanceof HttpSessionManager ? ($tenant === '' || $options !== null) : $tenant !== '') {
            throw new InvalidArgumentException('A managed HTTP pull exchange requires an explicit tenant and fixed route dial policy.');
        }
        if (!$dispatcher->usesLoop($scope->loop())) {
            throw new InvalidArgumentException('HTTP pull exchange and coroutine scope require the same reactor.');
        }
    }

    /**
     * Return when final response headers arrive; consume or close the remaining body explicitly.
     * @throws \Throwable
     */
    #[\Override]
    public function send(ClientRequest $request): ClientResponseInterface
    {
        $this->scope->assertActiveTask();
        $response = new ClientPullResponse($this->scope);

        try {
            $response->retainHandle($this->dispatch($request, $response));
            $response->awaitHeaders();

            return $response;
        } catch (Throwable $error) {
            try {
                $response->close();
            } catch (Throwable) {
                // Preserve the originating failure after rollback.
            }

            throw $error;
        }
    }

    /** @throws \Throwable */
    private function dispatch(ClientRequest $request, ClientPullResponse $response): OutboundHttpHandle
    {
        if ($this->dispatcher instanceof HttpSessionManager) {
            return $this->dispatcher->send(
                $this->tenant,
                $request,
                $response->publishHeaders(...),
                $response->responseObserver(),
                $response->complete(...),
            );
        }

        return $this->dispatcher->send(
            $request,
            $response->publishHeaders(...),
            $response->responseObserver(),
            $response->complete(...),
            $this->options,
        );
    }
}
