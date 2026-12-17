<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Infocyph\Runwire\Exception\ProcessException;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Process\TerminalOptions;
use ReflectionExtension;
use ReflectionFunction;
use Throwable;

/** @internal Owns the optional native terminal entrypoints and startup handshake. */
final class NativeTerminal
{
    private readonly ReflectionFunction $open;

    private readonly ReflectionFunction $read;

    private readonly ReflectionFunction $resize;

    private readonly ReflectionFunction $write;

    private string $startup = '';

    /**
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    public function __construct(public readonly TerminalOptions $options)
    {
        if (!self::supported()) {
            throw new ProcessStartException('Native PTY requires the optional Linux NTS CLI extension.');
        }

        try {
            $functions = new ReflectionExtension('runwire_native')->getFunctions();
            $this->open = self::entrypoint($functions, 'runwire_native_pty_open');
            $this->read = self::entrypoint($functions, 'runwire_native_pty_read');
            $this->resize = self::entrypoint($functions, 'runwire_native_pty_resize');
            $this->write = self::entrypoint($functions, 'runwire_native_pty_write');
        } catch (Throwable $error) {
            throw new ProcessStartException('Unable to obtain native PTY capability.', previous: $error);
        }
    }

    /** Require every native operation; no pipe or inherited-terminal fallback. */
    public static function supported(): bool
    {
        return PHP_OS_FAMILY === 'Linux' && PHP_SAPI === 'cli' && !PHP_ZTS
            && function_exists('posix_getpgid') && function_exists('posix_kill')
            && extension_loaded('runwire_native') && function_exists('runwire_native_pty_open')
            && function_exists('runwire_native_pty_read') && function_exists('runwire_native_pty_write')
            && function_exists('runwire_native_pty_resize');
    }

    /**
     * @return array{resource,resource,resource}
     * @throws \Throwable
     */
    public function allocate(): array
    {
        $streams = $this->open->invoke($this->options->rows, $this->options->columns);
        if (!is_array($streams) || !array_is_list($streams) || count($streams) !== 3) {
            throw new ProcessStartException('Native PTY returned an invalid descriptor manifest.');
        }

        return [self::stream($streams[0]), self::stream($streams[1]), self::stream($streams[2])];
    }

    /**
     * Resolve the explicitly trusted helper once, before crossing the process boundary.
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    public function helper(): string
    {
        $path = realpath($this->options->helper);
        if ($path === false || !is_file($path) || !is_executable($path)) {
            throw new ProcessStartException('Native terminal helper is unavailable.');
        }

        return $path;
    }

    /**
     * @param resource $stream
     * @throws \Throwable
     */
    public function read(mixed $stream, int $bytes): ?string
    {
        $value = $this->read->invoke($stream, $bytes);
        if ($value !== null && !is_string($value)) {
            throw new ProcessException('Native terminal returned invalid read data.');
        }

        return $value;
    }

    /**
     * @param resource $stream
     * @throws \Throwable
     */
    public function resize(mixed $stream, int $rows, int $columns): void
    {
        TerminalOptions::validateSize($rows, $columns);
        $this->resize->invoke($stream, $rows, $columns);
    }

    /**
     * The helper must mark controlling-terminal setup and close its startup pipe on exec.
     * @param resource $stream
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    public function startupComplete(mixed $stream): bool
    {
        $bytes = fread($stream, 2);
        if ($bytes === false) {
            throw new ProcessStartException('Unable to read native terminal startup status.');
        }
        $this->startup .= $bytes;
        if ($this->startup !== '' && $this->startup !== 'R') {
            throw new ProcessStartException('Native terminal setup or command exec failed.');
        }
        if (!feof($stream)) {
            return false;
        }
        if ($this->startup !== 'R') {
            throw new ProcessStartException('Native terminal helper exited before establishing a controlling terminal.');
        }

        return true;
    }

    /**
     * @param resource $stream
     * @throws \Throwable
     */
    public function write(mixed $stream, string $bytes): ?int
    {
        $value = $this->write->invoke($stream, $bytes);
        if ($value !== null && (!is_int($value) || $value < 0 || $value > strlen($bytes))) {
            throw new ProcessException('Native terminal returned invalid write progress.');
        }

        return $value;
    }

    /**
     * @param array<string, ReflectionFunction> $functions
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private static function entrypoint(array $functions, string $name): ReflectionFunction
    {
        return $functions[$name] ?? throw new ProcessStartException('Native terminal entrypoint is missing.');
    }

    /**
     * @return resource
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private static function stream(mixed $value): mixed
    {
        if (!is_resource($value) || get_resource_type($value) !== 'stream') {
            throw new ProcessStartException('Native terminal returned an invalid stream.');
        }

        return $value;
    }
}
