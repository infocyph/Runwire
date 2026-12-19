<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Internal\BodyReader;
use Infocyph\Runwire\Http\Internal\ResponseDrainWaiter;
use Infocyph\Runwire\Network\WriteResult;
use InvalidArgumentException;
use RuntimeException;

/**
 * Copies an authorized stream into one response using bounded coroutine-aware backpressure.
 */
final readonly class ResponseTransfer
{
    private const int DEFAULT_CHUNK_BYTES = 65_536;

    private const int DEFAULT_CHUNKS_PER_TURN = 8;

    /**
     * Stream received HTTP bytes into the writer using the current request scope.
     * The caller retains ownership of the body and its validated trailers.
     * @throws \Throwable
     */
    public static function body(
        CoroutineScope $scope,
        RequestBodyInterface $source,
        ResponseWriterInterface $writer,
        int $chunkBytes = self::DEFAULT_CHUNK_BYTES,
        int $chunksPerTurn = self::DEFAULT_CHUNKS_PER_TURN,
    ): int {
        self::assertChunkPolicy($chunkBytes, $chunksPerTurn);
        $reader = new BodyReader($scope, $source);
        $reader->closeWhen($writer);
        $transferred = 0;
        $chunksThisTurn = 0;
        $drainWaiter = null;

        while (($chunk = $reader->read($chunkBytes)) !== null) {
            $transferred += strlen($chunk);
            self::writeChunk($scope, $writer, $chunk, $chunksPerTurn, $chunksThisTurn, $drainWaiter);
        }
        self::assertAccepted($scope, $writer->end());

        return $transferred;
    }

    /**
     * Transfer a stream into the response and end it at source EOF.
     *
     * The caller owns response status/headers. This helper owns only body pumping and,
     * by default, closes the source resource when the transfer completes or fails.
     *
     * @param resource $source
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public static function stream(
        CoroutineScope $scope,
        mixed $source,
        ResponseWriterInterface $writer,
        int $chunkBytes = self::DEFAULT_CHUNK_BYTES,
        int $chunksPerTurn = self::DEFAULT_CHUNKS_PER_TURN,
        bool $closeSource = true,
    ): int {
        self::assertStream($source);
        self::assertChunkPolicy($chunkBytes, $chunksPerTurn);
        $metadata = stream_get_meta_data($source);
        $wasBlocking = self::wasBlocking($metadata);
        if (!stream_set_blocking($source, false)) {
            throw new RuntimeException('Unable to make response transfer source non-blocking.');
        }

        try {
            return self::pump($scope, $source, $writer, $chunkBytes, $chunksPerTurn);
        } finally {
            self::releaseSource($source, $closeSource, $wasBlocking);
        }
    }

    /**
     * @throws \RuntimeException
     */
    private static function assertAccepted(CoroutineScope $scope, WriteResult $result): void
    {
        if ($result->accepted()) {
            return;
        }

        $scope->cancellation()->throwIfCancelled();

        throw new RuntimeException(sprintf(
            'Response transfer write failed with state "%s".',
            $result->state->value,
        ));
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function assertChunkPolicy(int $chunkBytes, int $chunksPerTurn): void
    {
        if ($chunkBytes < 1 || $chunkBytes > 1_048_576) {
            throw new InvalidArgumentException('Response transfer chunk size must be between 1 and 1048576 bytes.');
        }
        if ($chunksPerTurn < 1 || $chunksPerTurn > 1_024) {
            throw new InvalidArgumentException('Response transfer chunks per turn must be between 1 and 1024.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function assertStream(mixed $source): void
    {
        if (!is_resource($source) || get_resource_type($source) !== 'stream') {
            throw new InvalidArgumentException('Response transfer source must be a live stream resource.');
        }
    }

    /**
     * @param resource $source
     * @throws \Throwable
     */
    private static function pump(
        CoroutineScope $scope,
        mixed $source,
        ResponseWriterInterface $writer,
        int $chunkBytes,
        int $chunksPerTurn,
    ): int {
        $transferred = 0;
        $chunksThisTurn = 0;
        $drainWaiter = null;

        while (true) {
            $scope->cancellation()->throwIfCancelled();
            $chunk = fread($source, max(1, $chunkBytes));
            if ($chunk === false) {
                throw new RuntimeException('Unable to read response transfer source.');
            }
            if ($chunk === '') {
                if (feof($source)) {
                    self::assertAccepted($scope, $writer->end());

                    return $transferred;
                }

                $scope->waitReadable($source);

                continue;
            }

            $transferred += strlen($chunk);
            self::writeChunk($scope, $writer, $chunk, $chunksPerTurn, $chunksThisTurn, $drainWaiter);
        }
    }

    private static function releaseSource(mixed $source, bool $closeSource, bool $wasBlocking): void
    {
        if (!is_resource($source)) {
            return;
        }
        if ($closeSource) {
            fclose($source);

            return;
        }
        if ($wasBlocking) {
            stream_set_blocking($source, true);
        }
    }

    /** @param array<string, mixed> $metadata */
    private static function wasBlocking(array $metadata): bool
    {
        return array_key_exists('blocked', $metadata)
            ? (bool) $metadata['blocked']
            : true;
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private static function writeChunk(
        CoroutineScope $scope,
        ResponseWriterInterface $writer,
        string $chunk,
        int $chunksPerTurn,
        int &$chunksThisTurn,
        ?ResponseDrainWaiter &$drainWaiter,
    ): void {
        $result = $writer->write($chunk);
        self::assertAccepted($scope, $result);

        if ($result->pressured()) {
            ($drainWaiter ??= new ResponseDrainWaiter($writer))->await($scope);
            $chunksThisTurn = 0;

            return;
        }

        ++$chunksThisTurn;
        if ($chunksThisTurn >= $chunksPerTurn) {
            $chunksThisTurn = 0;
            $scope->yieldNow();
        }
    }
}
