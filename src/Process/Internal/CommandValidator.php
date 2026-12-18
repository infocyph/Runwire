<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Process\Command;
use Infocyph\Runwire\Process\ProcessPolicy;

/**
 * Validates process commands against the configured execution policy.
 */
final readonly class CommandValidator
{
    /**
     * Creates a validator for the supplied process policy.
     */
    public function __construct(private ProcessPolicy $policy) {}

    /**
     * Validates and normalizes a command for execution.
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    public function validate(Command $command): PreparedCommand
    {
        if ($command->timeoutSeconds > $this->policy->maxTimeoutSeconds) {
            throw new ProcessStartException('Command timeout exceeds the process policy ceiling.');
        }

        if ($command->terminationGraceSeconds > $this->policy->maxTerminationGraceSeconds) {
            throw new ProcessStartException('Termination grace exceeds the process policy ceiling.');
        }

        if ($command->maxOutputBytes > $this->policy->maxOutputBytes) {
            throw new ProcessStartException('Command output limit exceeds the process policy ceiling.');
        }

        if ($command->inheritInput && !$this->policy->allowInheritedInput) {
            throw new ProcessStartException('Inherited stdin is not allowed by process policy.');
        }

        if (is_string($command->stdin) && strlen($command->stdin) > $this->policy->maxStdinBytes) {
            throw new ProcessStartException('stdin exceeds the process policy byte limit.');
        }

        $executable = $this->executable($command->executable);
        $arguments = $this->arguments($command->arguments, strlen($executable) + 1);
        $environment = $this->environment($command->environment, $command->inheritEnvironment);
        $cwd = $this->cwd($command->cwd);

        return new PreparedCommand(
            command: $command,
            argv: [$executable, ...$arguments],
            environment: $environment,
            cwd: $cwd,
        );
    }

    private static function windowsExecutablePath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        $suffix = preg_match('~^[A-Za-z]:/~D', $normalized) === 1 ? substr($normalized, 2) : $normalized;

        return !str_starts_with($normalized, '//?/') && !str_starts_with($normalized, '//./')
            && !str_contains($suffix, ':') && str_ends_with(strtolower($normalized), '.exe');
    }

    /**
     * @param list<string> $arguments
     * @return list<string>
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function arguments(array $arguments, int $totalBytes): array
    {
        if (count($arguments) > $this->policy->maxArgumentCount) {
            throw new ProcessStartException('Argument count exceeds the process policy limit.');
        }

        if ($totalBytes > $this->policy->maxArgvBytes) {
            throw new ProcessStartException('Combined argv exceeds the process policy byte limit.');
        }

        foreach ($arguments as $argument) {
            $bytes = strlen($argument);
            if (str_contains($argument, "\0")) {
                throw new ProcessStartException('Process arguments cannot contain NUL bytes.');
            }

            if ($bytes > $this->policy->maxArgumentBytes) {
                throw new ProcessStartException('A process argument exceeds the per-argument byte limit.');
            }

            $totalBytes += $bytes + 1;
            if ($totalBytes > $this->policy->maxArgvBytes) {
                throw new ProcessStartException('Combined argv exceeds the process policy byte limit.');
            }
        }

        return $arguments;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function cwd(?string $cwd): ?string
    {
        if ($cwd === null) {
            return null;
        }

        if (str_contains($cwd, "\0")) {
            throw new ProcessStartException('Working directory cannot contain NUL bytes.');
        }
        $resolved = realpath($cwd);
        if ($resolved === false || !is_dir($resolved)) {
            throw new ProcessStartException('Working directory does not exist.');
        }

        foreach ($this->policy->allowedCwdRoots as $root) {
            $rootResolved = realpath($root);
            if ($rootResolved !== false && $this->inside($resolved, $rootResolved)) {
                return $resolved;
            }
        }

        throw new ProcessStartException('Working directory is outside allowed roots.');
    }

    /**
     * @param array<string, string> $environment
     * @return array<string, string>
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function environment(array $environment, bool $inherit): array
    {
        if ($inherit) {
            $environment = array_replace($this->inheritedEnvironment(), $environment);
        }
        if (count($environment) > $this->policy->maxEnvironmentCount) {
            throw new ProcessStartException('Environment entry count exceeds the process policy limit.');
        }

        $allowed = array_fill_keys($this->policy->allowedEnvironmentKeys, true);
        $totalBytes = 0;
        if (PHP_OS_FAMILY === 'Windows' && count(array_unique(array_map(strtolower(...), array_keys($environment)))) !== count($environment)) {
            throw new ProcessStartException('Environment variable names must be unique on Windows.');
        }

        foreach ($environment as $name => $value) {
            $this->validateEnvironmentEntry($name, $value, $allowed);
            $totalBytes += strlen($name) + strlen($value) + 2;
            if ($totalBytes > $this->policy->maxEnvironmentBytes) {
                throw new ProcessStartException('Combined environment exceeds the process policy byte limit.');
            }
        }

        return $environment;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function executable(string $executable): string
    {
        if (str_contains($executable, "\0")) {
            throw new ProcessStartException('Executable path cannot contain NUL bytes.');
        }
        $resolved = $this->isAbsolute($executable)
            ? $this->resolveExecutable($executable)
            : $this->searchExecutable($executable);
        if ($resolved === null) {
            throw new ProcessStartException('Executable is unavailable or outside trusted search roots.');
        }

        $allowed = $this->policy->allowedExecutables;
        if ($allowed === null) {
            return $resolved;
        }

        foreach ($allowed as $candidate) {
            $candidateResolved = realpath($candidate);
            if ($candidateResolved !== false && hash_equals($candidateResolved, $resolved)) {
                return $resolved;
            }
        }

        throw new ProcessStartException('Executable is not allowed by process policy.');
    }

    /**
     * @return array<string, string>
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function inheritedEnvironment(): array
    {
        if ($this->policy->inheritedEnvironmentKeys === []) {
            throw new ProcessStartException('Environment inheritance requires explicitly granted keys.');
        }

        $inherited = [];
        foreach ($this->policy->inheritedEnvironmentKeys as $key) {
            $value = getenv($key, local_only: true);
            if ($value !== false) {
                $inherited[$key] = $value;
            }
        }

        return $inherited;
    }

    private function inside(string $path, string $root): bool
    {
        if ($root === DIRECTORY_SEPARATOR) {
            return str_starts_with($path, DIRECTORY_SEPARATOR);
        }

        $root = rtrim($root, DIRECTORY_SEPARATOR);

        return $path === $root || str_starts_with($path, $root . DIRECTORY_SEPARATOR);
    }

    private function isAbsolute(string $path): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return str_starts_with($path, '/');
        }

        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, '//?/') || str_starts_with($path, '//./')) {
            return false;
        }

        return preg_match('~^[A-Za-z]:/~D', $path) === 1
            || preg_match('~^//[^/]+/[^/]+(?:/|$)~D', $path) === 1;
    }

    private function resolveExecutable(string $path): ?string
    {
        if (PHP_OS_FAMILY === 'Windows' && !self::windowsExecutablePath($path)) {
            return null;
        }

        $resolved = realpath($path);
        if ($resolved === false
            || (PHP_OS_FAMILY === 'Windows' && !self::windowsExecutablePath($resolved))) {
            return null;
        }

        return is_file($resolved) && is_executable($resolved) ? $resolved : null;
    }

    /** @throws \Infocyph\Runwire\Exception\ProcessStartException */
    private function searchExecutable(string $name): ?string
    {
        if (!$this->validBasename($name) || $this->policy->executableSearchDirectories === []) {
            throw new ProcessStartException('Executable path must be absolute unless a trusted basename search is configured.');
        }

        if (PHP_OS_FAMILY === 'Windows' && !str_ends_with(strtolower($name), '.exe')) {
            $name .= '.exe';
        }
        foreach ($this->policy->executableSearchDirectories as $directory) {
            $root = $this->searchRoot($directory);
            if ($root === null) {
                continue;
            }
            $resolved = $this->resolveExecutable(rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name);
            if ($resolved !== null && $this->inside($resolved, $root)) {
                return $resolved;
            }
        }

        return null;
    }

    /** @throws \Infocyph\Runwire\Exception\ProcessStartException */
    private function searchRoot(string $directory): ?string
    {
        if (!$this->isAbsolute($directory)) {
            throw new ProcessStartException('Executable search roots must be absolute.');
        }
        $root = realpath($directory);

        return $root !== false && is_dir($root) ? $root : null;
    }

    /**
     * @param array<string, true> $allowed
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function validateEnvironmentEntry(string $name, string $value, array $allowed): void
    {
        if ($name === '' || str_contains($name, '=') || str_contains($name, "\0")) {
            throw new ProcessStartException('Invalid environment variable name.');
        }
        if (!isset($allowed[$name])) {
            throw new ProcessStartException('Environment variable is not allowed.');
        }
        if (str_contains($value, "\0") || strlen($value) > $this->policy->maxEnvironmentValueBytes) {
            throw new ProcessStartException('Environment variable exceeds policy.');
        }
    }

    private function validBasename(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..'
            && !str_contains($name, '/') && !str_contains($name, '\\') && !str_contains($name, ':');
    }
}
