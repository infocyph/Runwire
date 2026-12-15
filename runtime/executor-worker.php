<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Private off-loop worker entry point. No Composer bootstrap, global hooks or
 * caller-provided PHP code is executed in the child.
 */
const MAX_MESSAGE_BYTES = 1_600_000;
const MAX_FILE_BYTES = 1_048_576;
const MAX_COPY_BYTES = 67_108_864;

$ipcKey = getenv('RUNWIRE_EXECUTOR_IPC_KEY');
if (!is_string($ipcKey) || preg_match('/\A[0-9a-fA-F]{64}\z/', $ipcKey) !== 1) {
    throw new RuntimeException('Executor worker requires a private per-process IPC authorization key.');
}
putenv('RUNWIRE_EXECUTOR_IPC_KEY');

/**
 * Worker-side opt-in path boundary. Rejects lexical traversal, symlinked
 * ancestors/leaf and off-root parents without filesystem syscalls on the loop.
 * The check is intentionally NOT an openat2/dirfd race-free sandbox.
 * Only HMAC-authenticated requests from the owning trusted process reach this
 * private worker. Unrestricted-root mode preserves the caller's own file authority;
 * the operation cannot access more than that caller already can.
 * @param array<mixed> $args
 * @return non-empty-string
 * @throws \InvalidArgumentException
 * @throws \RuntimeException
 * @psalm-taint-specialize
 * @psalm-taint-escape file
 * @psalm-taint-escape ssrf
 * @psalm-taint-escape url_component
 * @psalm-taint-escape url_path
 */
function guardFilePath(array $args, string $name): string
{
    $path = decodeFilePath($args, $name);
    if (!is_string($path) || $path === '' || strlen($path) > 4096
        || str_contains($path, "\0") || str_contains($path, '://')) {
        throw new InvalidArgumentException('Invalid executor filesystem path or stream wrapper.');
    }
    guardFileDataKind($args, $name, $path);
    $root = decodeFilePath($args, 'root');
    if ($root === null) {
        return $path;
    }
    if ($root === '' || strlen($root) > 4096 || str_contains($root, "\0")
        || str_contains($root, '://')) {
        throw new InvalidArgumentException('Invalid restricted filesystem path.');
    }
    $canonicalRoot = realpath($root);
    if ($canonicalRoot === false || !is_dir($canonicalRoot)
        || rtrim($root, '/') !== rtrim($canonicalRoot, '/')) {
        throw new RuntimeException('Restricted filesystem root must be an existing canonical directory.');
    }
    $prefix = rtrim($canonicalRoot, '/') . '/';
    if (!str_starts_with($path, $prefix)) {
        throw new RuntimeException('Filesystem path escapes its configured root.');
    }
    guardFilePathSegments(substr($path, strlen($prefix)), $canonicalRoot);
    $parent = realpath(dirname($path));
    if ($parent === false || ($parent !== $canonicalRoot && !str_starts_with($parent, $prefix))) {
        throw new RuntimeException('Filesystem parent is outside the configured root.');
    }
    guardFilePathPermissions($args, $name, $path, $parent);

    return $path;
}

/**
 * Decode a bounded canonical byte representation before the single path guard.
 * Legacy direct executor callers may supply plain JSON paths, but not both.
 *
 * @param array<mixed> $args
 * @throws \InvalidArgumentException
 */
function decodeFilePath(array $args, string $name): ?string
{
    $encodedKey = $name . '_b64';
    if (!array_key_exists($encodedKey, $args)) {
        $path = $args[$name] ?? null;
        if ($path !== null && !is_string($path)) {
            throw new InvalidArgumentException('Invalid executor filesystem path type.');
        }

        return $path;
    }
    if (array_key_exists($name, $args)) {
        throw new InvalidArgumentException('Ambiguous executor filesystem path encoding.');
    }
    $encoded = $args[$encodedKey];
    if ($encoded === null) {
        return null;
    }
    if (!is_string($encoded) || strlen($encoded) > 5_464) {
        throw new InvalidArgumentException('Invalid executor filesystem path encoding.');
    }
    $decoded = base64_decode($encoded, true);
    if ($decoded === false || strlen($decoded) > 4096 || base64_encode($decoded) !== $encoded) {
        throw new InvalidArgumentException('Invalid executor filesystem path encoding.');
    }

    return $decoded;
}

/**
 * Refuse special-file I/O before opening potentially blocking FIFOs or devices.
 * Metadata and unlink operations retain existing file-kind semantics.
 *
 * @param array<mixed> $args
 * @throws \RuntimeException
 */
function guardFileDataKind(array $args, string $name, string $path): void
{
    if ($name !== 'path' || (!isset($args['length']) && !isset($args['data']) && !isset($args['mode']))) {
        return;
    }

    clearstatcache(true, $path);
    if (file_exists($path) && !is_file($path)) {
        throw new RuntimeException('Executor bounded file operations require a regular file.');
    }
}

/**
 * @internal Validate components without a path mutation or symlink hop.
 * @throws \RuntimeException
 */
function guardFilePathSegments(string $relative, string $canonicalRoot): void
{
    $parts = explode('/', $relative);
    if ($relative === '' || in_array('', $parts, true) || in_array('.', $parts, true)
        || in_array('..', $parts, true)) {
        throw new RuntimeException('Filesystem path traversal is forbidden.');
    }
    $current = rtrim($canonicalRoot, '/');
    foreach ($parts as $part) {
        $current .= '/' . $part;
        clearstatcache(true, $current);
        if (is_link($current)) {
            throw new RuntimeException('Filesystem symlink traversal is forbidden.');
        }
    }
}

/**
 * @param array<mixed> $args
 * @throws \RuntimeException
 */
function guardFilePathPermissions(array $args, string $name, string $path, string $parent): void
{
    $parentMode = fileperms($parent);
    if ($parentMode === false || ($parentMode & 0111) === 0) {
        throw new RuntimeException('Restricted filesystem parent lacks directory search permission.');
    }
    $leafMode = file_exists($path) ? fileperms($path) : false;
    if ($leafMode === false || $name !== 'path') {
        return;
    }
    if ((isset($args['length']) || in_array($args['mode'] ?? null, ['read', 'read_write'], true)) && ($leafMode & 0444) === 0) {
        throw new RuntimeException('Restricted filesystem file is not readable.');
    }
    if ((isset($args['data']) || in_array($args['mode'] ?? null, ['write', 'read_write'], true)) && ($leafMode & 0222) === 0) {
        throw new RuntimeException('Restricted filesystem file is not writable.');
    }
}

/**
 * Open exactly one regular-file descriptor per reserved worker.
 * The owning executor never receives the stream resource.
 *
 * @param array<mixed> $args
 * @return array{stream:resource,mode:string}
 * @throws \Throwable
 */
function createFileSession(array $args): array
{
    $mode = $args['mode'] ?? null;
    if (!is_string($mode) || !in_array($mode, ['read', 'write', 'read_write'], true)) {
        throw new InvalidArgumentException('Invalid or occupied executor file session.');
    }
    $path = guardFilePath($args, 'path');
    $stream = fopen($path, match ($mode) {
        'read' => 'rb',
        'write' => 'cb',
        default => 'c+b',
    });
    if ($stream === false) {
        throw new RuntimeException('File session could not open its destination.');
    }

    try {
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException('Executor file sessions require a regular file.');
        }
        if (decodeFilePath($args, 'root') !== null && !matchesRegularFileEntry($stat, $path)) {
            throw new RuntimeException('Restricted filesystem descriptor identity changed during open.');
        }
    } catch (Throwable $error) {
        fclose($stream);

        throw $error;
    }

    return ['stream' => $stream, 'mode' => $mode];
}

/**
 * @param array<mixed> $args
 * @param array{stream:resource,mode:string}|null $session
 * @param-out array{stream:resource,mode:string} $session
 * @throws \Throwable
 */
function openFileSession(array $args, ?array &$session): bool
{
    if ($session !== null) {
        throw new InvalidArgumentException('Executor file session is already occupied.');
    }
    $session = createFileSession($args);

    return true;
}

/**
 * Release the descriptor before acknowledging that this worker is reusable.
 * @param array{stream:resource,mode:string}|null $session
 * @param-out null $session
 * @throws \RuntimeException
 */
function closeFileSession(?array &$session): bool
{
    if ($session === null) {
        throw new RuntimeException('Executor file session is already closed.');
    }
    $stream = $session['stream'];
    $session = null;
    if (!fclose($stream)) {
        throw new RuntimeException('Executor file session close failed.');
    }

    return true;
}

/**
 * @param array{stream:resource,mode:string}|null $session
 * @return resource
 * @throws \RuntimeException
 */
function fileSessionStream(?array $session, string $access): mixed
{
    if ($session === null || ($access === 'read' && $session['mode'] === 'write')
        || ($access === 'write' && $session['mode'] === 'read')) {
        throw new RuntimeException('File session is closed or its mode forbids the operation.');
    }

    return $session['stream'];
}

/**
 * @param array<mixed> $args
 * @param array{stream:resource,mode:string}|null $session
 * @throws \Throwable
 */
function readFileSession(array $args, ?array $session): string
{
    $length = $args['length'] ?? null;
    $offset = $args['offset'] ?? null;
    if (!is_int($length) || $length < 0 || $length > MAX_FILE_BYTES
        || !is_int($offset) || $offset < 0 || $offset > PHP_INT_MAX - $length) {
        throw new InvalidArgumentException('Invalid file session read range.');
    }

    return readFileBytes(fileSessionStream($session, 'read'), $length, $offset);
}

/**
 * Read one validated range on an already checked regular descriptor.
 * @param resource $stream
 * @throws \RuntimeException
 */
function readFileBytes(mixed $stream, int $length, int $offset): string
{
    if (fseek($stream, $offset, SEEK_SET) !== 0) {
        throw new RuntimeException('File session read offset cannot be positioned.');
    }
    $bytes = $length === 0 ? '' : stream_get_contents($stream, $length);
    if ($bytes === false) {
        throw new RuntimeException('File session read failed.');
    }

    return base64_encode($bytes);
}

/**
 * @param array<mixed> $args
 * @param array{stream:resource,mode:string}|null $session
 * @throws \Throwable
 */
function writeFileSession(array $args, ?array $session): int
{
    $encoded = $args['data'] ?? null;
    $offset = $args['offset'] ?? null;
    if (!is_string($encoded) || strlen($encoded) > 1_400_000 || !is_int($offset) || $offset < 0) {
        throw new InvalidArgumentException('Invalid file session write range.');
    }
    $data = base64_decode($encoded, true);
    if (!is_string($data) || strlen($data) > MAX_FILE_BYTES || $offset > PHP_INT_MAX - strlen($data)) {
        throw new InvalidArgumentException('File session payload exceeds its bounded range.');
    }

    return writeFileBytes(fileSessionStream($session, 'write'), $data, $offset);
}

/**
 * @param resource $stream
 * @throws \RuntimeException
 */
function writeFileBytes(mixed $stream, string $data, int $offset): int
{
    if (fseek($stream, $offset, SEEK_SET) !== 0) {
        throw new RuntimeException('File write offset cannot be positioned.');
    }
    $length = strlen($data);
    $written = 0;
    while ($written < $length) {
        $count = fwrite($stream, substr($data, $written, min(8192, $length - $written)));
        if ($count === false || $count === 0) {
            throw new RuntimeException('File write did not complete.');
        }
        $written += $count;
    }
    if (!fflush($stream)) {
        throw new RuntimeException('File buffered write flush failed.');
    }

    return $written;
}

/**
 * @param array{stream:resource,mode:string}|null $session
 * @return array{size:int,mtime:int,mode:int}
 * @throws \RuntimeException
 */
function statFileSession(?array $session): array
{
    $stat = fstat(fileSessionStream($session, 'stat'));
    if ($stat === false) {
        throw new RuntimeException('File session stat failed.');
    }

    return ['size' => $stat['size'], 'mtime' => $stat['mtime'], 'mode' => $stat['mode']];
}

/**
 * @param array{stream:resource,mode:string}|null $session
 * @throws \RuntimeException
 */
function syncFileSession(?array $session, bool $durable): bool
{
    $stream = fileSessionStream($session, 'write');
    if (!fflush($stream) || ($durable && !fsync($stream))) {
        throw new RuntimeException('File session flush or sync failed.');
    }

    return true;
}

/**
 * Open one copy endpoint through the exact same descriptor and path policy.
 * @param array<mixed> $args
 * @return resource
 * @throws \Throwable
 */
function openCopyEndpoint(array $args, string $name, string $mode): mixed
{
    return createFileSession([
        'path' => decodeFilePath($args, $name),
        'root' => decodeFilePath($args, 'root'),
        'mode' => $mode,
    ])['stream'];
}

/**
 * Refuse aliases using the opened descriptors rather than path equality.
 * @param resource $source
 * @param resource $destination
 * @throws \RuntimeException
 */
function assertDistinctFileIdentity(mixed $source, mixed $destination): void
{
    $from = fstat($source);
    $to = fstat($destination);
    if ($from === false || $to === false || $from['ino'] <= 0 || $to['ino'] <= 0) {
        throw new RuntimeException('File copy requires available descriptor identity.');
    }
    if ($from['dev'] === $to['dev'] && $from['ino'] === $to['ino']) {
        throw new RuntimeException('File copy source and destination identify the same file.');
    }
}

/**
 * Bounded descriptor-to-descriptor copy, preserving destination bytes outside
 * the copied range. No whole-file IPC buffer, truncation or rollback promise.
 *
 * @param array<mixed> $args
 * @throws \Throwable
 */
function copyFileRange(array $args): int
{
    $length = $args['length'] ?? null;
    $fromOffset = $args['fromOffset'] ?? null;
    $toOffset = $args['toOffset'] ?? null;
    if (!is_int($length) || $length < 0 || $length > MAX_COPY_BYTES
        || !is_int($fromOffset) || $fromOffset < 0 || $fromOffset > PHP_INT_MAX - $length
        || !is_int($toOffset) || $toOffset < 0 || $toOffset > PHP_INT_MAX - $length) {
        throw new InvalidArgumentException('Invalid bounded file copy range.');
    }
    if ($length === 0) {
        return 0;
    }
    $source = openCopyEndpoint($args, 'from', 'read');

    try {
        $destination = openCopyEndpoint($args, 'to', 'write');

        try {
            assertDistinctFileIdentity($source, $destination);
            if (fseek($destination, $toOffset, SEEK_SET) !== 0) {
                throw new RuntimeException('File copy destination offset cannot be positioned.');
            }
            $copied = stream_copy_to_stream($source, $destination, $length, $fromOffset);
            if ($copied === false || !fflush($destination)) {
                throw new RuntimeException('File copy or buffered flush failed.');
            }

            return $copied;
        } finally {
            fclose($destination);
        }
    } finally {
        fclose($source);
    }
}

/**
 * Ensure the private stage is still the opened descriptor before publishing
 * or removing it. This is not a race-free directory authorization primitive.
 * @param resource $stream
 */
function matchesReplacementStage(mixed $stream, string $path): bool
{
    $descriptor = fstat($stream);

    return $descriptor !== false && matchesRegularFileEntry($descriptor, $path);
}

/**
 * Compare a descriptor snapshot with the current non-symlink regular entry.
 * This is a post-open identity check, not atomic directory confinement.
 * @param array{dev:int,ino:int,...} $descriptor
 */
function matchesRegularFileEntry(array $descriptor, string $path): bool
{
    clearstatcache(true, $path);
    $entry = lstat($path);

    return $entry !== false && ($entry['mode'] & 0170000) === 0100000
        && $descriptor['ino'] > 0 && $descriptor['dev'] === $entry['dev']
        && $descriptor['ino'] === $entry['ino'];
}

/**
 * Publish only within the same directory/device and only onto a regular
 * file or absent name. Caller controls a stable, non-hostile directory.
 * @param resource $stream
 * @throws \RuntimeException
 */
function assertReplacementTarget(mixed $stream, string $path): void
{
    clearstatcache(true, $path);
    if (is_link($path)) {
        throw new RuntimeException('Atomic replacement refuses a symbolic link target.');
    }
    if (!file_exists($path)) {
        return;
    }
    $target = stat($path);
    $stage = fstat($stream);
    if ($target === false || $stage === false || ($target['mode'] & 0170000) !== 0100000
        || $target['dev'] !== $stage['dev']) {
        throw new RuntimeException('Atomic replacement requires a same-device regular file target.');
    }
}

/**
 * Derive two guarded private names from a caller-retained secret, not a directory scan.
 * @param array<mixed> $args
 * @return array{string,string}
 * @throws \Throwable
 */
function replacementRecoveryPaths(array $args, string $path, string $key): array
{
    $root = decodeFilePath($args, 'root');
    if ($root === null || !str_starts_with($path, '/') || preg_match('/\A[a-f0-9]{64}\z/', $key) !== 1) {
        throw new InvalidArgumentException('Recoverable replacement requires a restricted root and a unique 32-byte hex key.');
    }
    $prefix = rtrim(dirname($path), '/') . '/.runwire-replace-' . hash('sha3-256', $key);
    $stage = guardFilePath(['path' => $prefix . '.stage', 'root' => $root, 'mode' => 'write'], 'path');
    $journal = guardFilePath(['path' => $prefix . '.journal', 'root' => $root, 'mode' => 'write'], 'path');
    if (hash_equals($stage, $path) || hash_equals($journal, $path)) {
        throw new InvalidArgumentException('Replacement target conflicts with its recovery names.');
    }

    return [$stage, $journal];
}

/**
 * Exclusively create an owner-only regular file.
 * @return resource
 * @throws \RuntimeException
 */
function openReplacementFile(string $path): mixed
{
    $oldMask = umask(0077);

    try {
        $stream = fopen($path, 'x+b');
    } finally {
        umask($oldMask);
    }
    if ($stream === false) {
        throw new RuntimeException('Could not exclusively create a private replacement file.');
    }

    return $stream;
}

/**
 * Write the authenticated device/inode receipt before modifying stage data.
 * @param resource $journal
 * @param resource $stage
 * @throws \Throwable
 */
function recordReplacementStage(mixed $journal, mixed $stage, string $path, string $key): void
{
    $identity = fstat($stage);
    if ($identity === false || ($identity['mode'] & 0170000) !== 0100000 || $identity['nlink'] !== 1) {
        throw new RuntimeException('Replacement stage identity is unavailable.');
    }
    $record = 'v1:' . $identity['dev'] . ':' . $identity['ino'];
    $receipt = $record . ':' . hash_hmac('sha3-256', $path . "\0" . $record, $key) . "\n";
    writeFileBytes($journal, $receipt, 0);
    if (!fsync($journal)) {
        throw new RuntimeException('Replacement recovery receipt sync failed.');
    }
}

/**
 * Remove an exclusively owned name only while its descriptor identity matches.
 * @param resource $stream
 * @throws \RuntimeException
 */
function removeReplacementFile(mixed $stream, string $path): void
{
    if (matchesReplacementStage($stream, $path) && !unlink($path)) {
        throw new RuntimeException('Replacement file cleanup failed.');
    }
}

/**
 * Stage and publish with the existing regular-file and same-device checks.
 * @param array<mixed> $args
 * @param resource|null $journal
 * @throws \Throwable
 */
function publishReplacement(array $args, string $path, string $stage, string $bytes, bool $sync, mixed $journal = null, ?string $key = null): bool
{
    $stream = openReplacementFile($stage);
    $published = false;

    try {
        if ($journal !== null && $key !== null) {
            recordReplacementStage($journal, $stream, $path, $key);
        }
        writeFileBytes($stream, $bytes, 0);
        if ($sync && !fsync($stream)) {
            throw new RuntimeException('Replacement file sync failed.');
        }
        $path = guardFilePath($args, 'path');
        assertReplacementTarget($stream, $path);
        if (!matchesReplacementStage($stream, $stage) || !rename($stage, $path)) {
            throw new RuntimeException('Atomic replacement publication failed.');
        }
        $published = true;

        return true;
    } finally {
        try {
            if (!$published) {
                removeReplacementFile($stream, $stage);
            }
        } finally {
            fclose($stream);
        }
    }
}

/**
 * Acquire the recovery journal before creating the stage and hold its lock until cleanup.
 * @param array<mixed> $args
 * @throws \Throwable
 */
function replaceWithReceipt(array $args, string $path, string $bytes, bool $sync, string $key): bool
{
    [$stage, $journalPath] = replacementRecoveryPaths($args, $path, $key);
    $journal = openReplacementFile($journalPath);

    try {
        if (!flock($journal, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Could not exclusively lock replacement recovery journal.');
        }

        return publishReplacement($args, $path, $stage, $bytes, $sync, $journal, $key);
    } finally {
        try {
            clearstatcache(true, $stage);
            if (!file_exists($stage) && !is_link($stage)) {
                removeReplacementFile($journal, $journalPath);
            }
        } finally {
            fclose($journal);
        }
    }
}

/**
 * Stage an owner-only file in the target directory and publish with host rename semantics.
 * @param array<mixed> $args
 * @throws \Throwable
 */
function replaceFile(array $args): bool
{
    $encoded = $args['data'] ?? null;
    $sync = $args['syncFile'] ?? false;
    $key = $args['recoveryKey'] ?? null;
    if (!is_string($encoded) || strlen($encoded) > 1_400_000 || !is_bool($sync) || ($key !== null && !is_string($key))) {
        throw new InvalidArgumentException('Invalid bounded replacement arguments.');
    }
    $bytes = base64_decode($encoded, true);
    if ($bytes === false || strlen($bytes) > MAX_FILE_BYTES) {
        throw new InvalidArgumentException('Replacement payload exceeds the one-operation limit.');
    }
    $path = guardFilePath($args, 'path');
    clearstatcache(true, $path);
    if (is_link($path)) {
        throw new RuntimeException('Atomic replacement refuses a symbolic link target.');
    }
    if ($key !== null) {
        return replaceWithReceipt($args, $path, $bytes, $sync, $key);
    }
    $stage = guardFilePath([
        'path' => rtrim(dirname($path), '/') . '/.runwire-replace-' . bin2hex(random_bytes(16)),
        'root' => decodeFilePath($args, 'root'),
        'mode' => 'write',
    ], 'path');

    return publishReplacement($args, $path, $stage, $bytes, $sync);
}

/**
 * Check a bounded receipt against the current regular stage entry without opening it.
 * @param resource $journal
 * @throws \RuntimeException
 */
function verifyReplacementReceipt(mixed $journal, string $stage, string $path, string $key): bool
{
    $receipt = stream_get_contents($journal, 257);
    if ($receipt === false || preg_match('/\A(v1:[0-9]+:[0-9]+):([a-f0-9]{64})\n\z/', $receipt, $parts) !== 1
        || !hash_equals(hash_hmac('sha3-256', $path . "\0" . $parts[1], $key), $parts[2])) {
        throw new RuntimeException('Replacement recovery receipt is missing or invalid.');
    }
    clearstatcache(true, $stage);
    if (!file_exists($stage)) {
        return false;
    }
    $entry = lstat($stage);
    if ($entry === false || ($entry['mode'] & 0170000) !== 0100000 || ($entry['mode'] & 0077) !== 0
        || $entry['nlink'] !== 1 || $parts[1] !== 'v1:' . $entry['dev'] . ':' . $entry['ino']) {
        throw new RuntimeException('Replacement recovery stage identity does not match its receipt.');
    }

    return true;
}

/**
 * Recover a verified abandoned stage after its originating operation is drained.
 * The journal lock rejects live ownership. A valid receipt also permits journal-only cleanup.
 * Missing proof never authorizes deletion;
 * the destination is never opened, removed or claimed to have been published.
 * @param array<mixed> $args
 * @throws \Throwable
 */
function recoverReplacement(array $args): bool
{
    $key = $args['recoveryKey'] ?? null;
    if (!is_string($key)) {
        throw new InvalidArgumentException('Replacement recovery key is required.');
    }
    $path = guardFilePath($args, 'path');
    [$stage, $journalPath] = replacementRecoveryPaths($args, $path, $key);
    clearstatcache(true, $journalPath);
    if (!file_exists($journalPath)) {
        clearstatcache(true, $stage);
        if (file_exists($stage)) {
            throw new RuntimeException('Replacement recovery stage exists without a journal.');
        }

        return false;
    }
    $entry = lstat($journalPath);
    if ($entry === false || ($entry['mode'] & 0170000) !== 0100000 || ($entry['mode'] & 0077) !== 0 || $entry['nlink'] !== 1) {
        throw new RuntimeException('Replacement recovery journal is not an owner-only regular file.');
    }
    $journal = fopen($journalPath, 'rb');
    if ($journal === false) {
        throw new RuntimeException('Replacement recovery journal cannot be opened.');
    }

    try {
        if (!flock($journal, LOCK_EX | LOCK_NB) || !matchesReplacementStage($journal, $journalPath)) {
            throw new RuntimeException('Replacement recovery journal is busy or its identity changed.');
        }
        $hasStage = verifyReplacementReceipt($journal, $stage, $path, $key);
        if ($hasStage && !unlink($stage)) {
            throw new RuntimeException('Verified replacement stage could not be removed.');
        }
        removeReplacementFile($journal, $journalPath);

        return $hasStage;
    } finally {
        fclose($journal);
    }
}

/** @var array{stream:resource,mode:string}|null $session */
$session = null;
$sequence = 0;

while (($line = fgets(STDIN, MAX_MESSAGE_BYTES + 2)) !== false) {
    if (strlen($line) > MAX_MESSAGE_BYTES || !str_ends_with($line, "\n")) {
        throw new RuntimeException('Executor received an oversized or unterminated request.');
    }

    $request = null;

    try {
        // Never interpret a request from a process that does not own this worker.
        $signature = substr($line, 0, 64);
        $payload = substr($line, 65, -1);
        if (strlen($line) < 67 || $line[64] !== ':'
            || $sequence === PHP_INT_MAX
            || !hash_equals(hash_hmac('sha256', ($sequence + 1) . ':' . $payload, $ipcKey), $signature)) {
            throw new InvalidArgumentException('Unauthenticated executor IPC request.');
        }
        ++$sequence;
        $request = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($request) || !isset($request['id'], $request['op']) || !is_int($request['id'])) {
            throw new InvalidArgumentException('Invalid worker request.');
        }

        $arguments = $request['args'] ?? [];
        if (!is_array($arguments)) {
            throw new InvalidArgumentException('Invalid worker arguments.');
        }

        if ($session !== null && !in_array($request['op'], ['file_read', 'file_write', 'file_stat', 'file_flush', 'file_sync', 'file_close'], true)) {
            throw new InvalidArgumentException('Reserved file session cannot execute unrelated operations.');
        }

        $value = match ($request['op']) {
            'file_open' => openFileSession($arguments, $session),
            'file_close' => closeFileSession($session),
            'file_read' => readFileSession($arguments, $session),
            'file_write' => writeFileSession($arguments, $session),
            'file_stat' => statFileSession($session),
            'file_flush' => syncFileSession($session, false),
            'file_sync' => syncFileSession($session, true),
            'copy' => copyFileRange($arguments),
            'replace' => replaceFile($arguments),
            'recover_replace' => recoverReplacement($arguments),
            'dns' => (static function (array $args): array {
                $host = $args['host'] ?? null;
                if (!is_string($host) || strlen($host) > 253 || $host === '' || str_contains($host, "\0")) {
                    throw new InvalidArgumentException('Invalid DNS host.');
                }
                set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

                try {
                    $records = dns_get_record($host, DNS_A | DNS_AAAA);
                    $fallback = $records === false || $records === []
                        ? gethostbynamel($host)
                        : false;
                } finally {
                    restore_error_handler();
                }
                $addresses = [];
                if (is_array($records)) {
                    foreach ($records as $record) {
                        $address = $record['ip'] ?? $record['ipv6'] ?? null;
                        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                            $addresses[] = $address;
                        }
                    }
                }
                if (is_array($fallback)) {
                    foreach ($fallback as $address) {
                        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                            $addresses[] = $address;
                        }
                    }
                }

                return array_values(array_unique($addresses));
            })($arguments),
            'read' => (static function (array $args): string {
                $length = $args['length'] ?? null;
                $offset = $args['offset'] ?? 0;
                if (!is_int($length) || $length < 0 || $length > MAX_FILE_BYTES
                    || !is_int($offset) || $offset < 0 || $offset > PHP_INT_MAX - $length) {
                    throw new InvalidArgumentException('Invalid bounded file read.');
                }
                $stream = createFileSession(['mode' => 'read'] + $args)['stream'];

                try {
                    return readFileBytes($stream, $length, $offset);
                } finally {
                    fclose($stream);
                }
            })($arguments),
            'write' => (static function (array $args): int {
                $encoded = $args['data'] ?? null;
                $offset = $args['offset'] ?? null;
                if (!is_string($encoded) || strlen($encoded) > 1_400_000
                    || !is_int($offset) || $offset < 0) {
                    throw new InvalidArgumentException('Invalid bounded file write.');
                }
                $data = base64_decode($encoded, true);
                if (!is_string($data) || strlen($data) > MAX_FILE_BYTES || $offset > PHP_INT_MAX - strlen($data)) {
                    throw new InvalidArgumentException('File write payload is invalid or exceeds the one-operation limit.');
                }
                $stream = createFileSession(['mode' => 'write'] + $args)['stream'];

                try {
                    return writeFileBytes($stream, $data, $offset);
                } finally {
                    fclose($stream);
                }
            })($arguments),
            'rename' => (static function (array $args): bool {
                $from = guardFilePath($args, 'from');
                $to = guardFilePath($args, 'to');
                if (!rename($from, $to)) {
                    throw new RuntimeException('File rename failed.');
                }

                return true;
            })($arguments),
            'unlink' => (static function (array $args): bool {
                $path = guardFilePath($args, 'path');
                if (!unlink($path)) {
                    throw new RuntimeException('File unlink failed.');
                }

                return true;
            })($arguments),
            'stat' => (static function (array $args): array {
                $path = guardFilePath($args, 'path');
                clearstatcache(true, $path);
                $stat = stat($path);
                if ($stat === false) {
                    throw new RuntimeException('File stat failed.');
                }

                return ['size' => $stat['size'], 'mtime' => $stat['mtime'], 'mode' => $stat['mode']];
            })($arguments),
            'sleep' => (static function (array $args): int {
                $milliseconds = $args['milliseconds'] ?? null;
                if (!is_int($milliseconds) || $milliseconds < 0 || $milliseconds > 2_000) {
                    throw new InvalidArgumentException('Worker fixture delay must be 0–2000 ms.');
                }
                $deadline = hrtime(true) + $milliseconds * 1_000_000;
                while (hrtime(true) < $deadline) {
                    usleep(1_000);
                }

                return $milliseconds;
            })($arguments),
            default => throw new InvalidArgumentException('Unsupported worker operation.'),
        };

        $response = ['id' => $request['id'], 'ok' => true, 'value' => $value];
    } catch (Throwable $error) {
        $response = [
            'id' => is_array($request ?? null) && is_int($request['id'] ?? null) ? $request['id'] : -1,
            'ok' => false,
            'error' => $error->getMessage(),
        ];
    }

    $encoded = json_encode($response, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    if (strlen($encoded) > MAX_MESSAGE_BYTES) {
        throw new RuntimeException('Executor response exceeds IPC limit.');
    }
    if (fwrite(STDOUT, $encoded . "\n") === false) {
        throw new RuntimeException('Executor output closed.');
    }
    fflush(STDOUT);
}
