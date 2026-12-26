<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Control\Internal;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** Formats status snapshots for the Composer binary. @internal */
final class StatusCommand
{
    private const string USAGE = "Usage: runwire status --socket PATH [--json] [--watch[=SAMPLES]]\n";

    /**
     * @param list<string> $arguments
     * @param resource $output
     * @param resource $errors
     */
    public static function run(array $arguments, mixed $output, mixed $errors): int
    {
        if (in_array($arguments, [['--help'], ['status', '--help']], true)) {
            fwrite($output, self::USAGE);

            return 0;
        }

        try {
            [$socket, $json, $samples] = self::options($arguments);

            return self::sample($socket, $json, $samples, $output);
        } catch (InvalidArgumentException $error) {
            fwrite($errors, $error->getMessage() . "\n" . self::USAGE);
        } catch (RuntimeException|JsonException $error) {
            fwrite($errors, $error->getMessage() . "\n");
        }

        return 2;
    }

    /** @param array<array-key, mixed> $status */
    private static function healthy(array $status): bool
    {
        if (!is_array($status['health'] ?? null)) {
            return false;
        }
        $health = $status['health'];

        return $health['live'] === true && $health['ready'] === true
            && $health['healthy'] === true && $health['draining'] === false;
    }

    /**
     * @param list<string> $arguments
     * @return array{string, bool, int}
     * @throws \InvalidArgumentException
     */
    private static function options(array $arguments): array
    {
        if (array_shift($arguments) !== 'status') {
            throw new InvalidArgumentException('Expected the status command.');
        }
        $socket = null;
        $json = false;
        $samples = 1;

        while (($option = array_shift($arguments)) !== null) {
            match (true) {
                $option === '--socket' => $socket = array_shift($arguments),
                $option === '--json' => $json = true,
                $option === '--watch' => $samples = 10,
                str_starts_with($option, '--watch=') => $samples = self::sampleCount(substr($option, 8)),
                default => throw new InvalidArgumentException('Unknown status option.'),
            };
        }
        if ($socket === null) {
            throw new InvalidArgumentException('Specify a control socket with --socket.');
        }

        return [$socket, $json, $samples];
    }

    /**
     * @param array<array-key, mixed> $status
     * @param resource $output
     */
    private static function printStatus(array $status, bool $healthy, mixed $output): void
    {
        fwrite($output, sprintf(
            "Runtime %s (PID %s)  %s\nGeneration %s  Workers %s ready / %s current / %s total  Pending restarts %s\n",
            self::text($status['runtime_id'] ?? null),
            self::text($status['master_pid'] ?? null),
            $healthy ? 'healthy' : 'degraded',
            self::text($status['generation'] ?? null),
            self::text($status['ready_worker_count'] ?? null),
            self::text($status['current_worker_count'] ?? null),
            self::text($status['worker_count'] ?? null),
            self::text($status['pending_restart_count'] ?? null),
        ));
        if (is_int($status['lifecycle_log_dropped_events'] ?? null)) {
            fwrite($output, sprintf("Dropped lifecycle records %d\n", $status['lifecycle_log_dropped_events']));
        }
        foreach (is_array($status['workers'] ?? null) ? $status['workers'] : [] as $worker) {
            if (!is_array($worker)) {
                continue;
            }
            fwrite($output, sprintf(
                "  %s[%s]  PID %s  generation %s  %s  restarts %s\n",
                self::text($worker['group'] ?? null),
                self::text($worker['slot'] ?? null),
                self::text($worker['pid'] ?? null),
                self::text($worker['generation'] ?? null),
                self::text($worker['state'] ?? null),
                self::text($worker['restart_count'] ?? null),
            ));
        }
    }

    /**
     * @param resource $output
     * @throws \RuntimeException
     * @throws \JsonException
     * @throws \InvalidArgumentException
     */
    private static function sample(string $socket, bool $json, int $samples, mixed $output): int
    {
        for ($sample = 0; $sample < $samples; ++$sample) {
            if ($sample > 0) {
                time_nanosleep(1, 0);
            }
            $status = StatusClient::read($socket);
            $healthy = self::healthy($status);
            if ($json) {
                fwrite($output, json_encode($status, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
            } else {
                self::printStatus($status, $healthy, $output);
            }
        }

        return ($healthy ?? false) ? 0 : 1;
    }

    /** @throws \InvalidArgumentException */
    private static function sampleCount(string $value): int
    {
        if (preg_match('/^[0-9]{1,4}$/D', $value) !== 1 || (int) $value < 1 || (int) $value > 3_600) {
            throw new InvalidArgumentException('Watch samples must be between 1 and 3600.');
        }

        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            return '?';
        }

        return preg_replace('/[^ -~]/', '?', (string) $value) ?? '?';
    }
}
