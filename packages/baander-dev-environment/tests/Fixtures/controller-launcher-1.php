<?php

declare(strict_types=1);

(static function (): void {
    $root = __DIR__;
    $assertPath = static function (string $path): void {
        for ($part = $path; $part !== dirname($part); $part = dirname($part)) {
            if (is_link($part)) {
                throw new RuntimeException('Refusing symlink controller path.');
            }
        }
    };
    $lock = static function (string $path, int $mode) use ($assertPath) {
        $assertPath($path);
        $mask = umask(0077);
        try {
            $stream = @fopen($path, 'x+be');
        } finally {
            umask($mask);
        }
        if ($stream === false) {
            $assertPath($path);
            $stream = @fopen($path, 'r+be');
        }
        if ($stream === false) {
            throw new RuntimeException('Cannot open controller lock.');
        }
        clearstatcache(true, $path);
        $info = lstat($path);
        $opened = fstat($stream);
        if ($info === false || $opened === false || ($info['mode'] & 0170000) !== 0100000 || $info['dev'] !== $opened['dev'] || $info['ino'] !== $opened['ino'] || !flock($stream, $mode)) {
            fclose($stream);
            throw new RuntimeException('Cannot acquire controller lock.');
        }
        return $stream;
    };
    // Report a refused selection on stderr directly: where PHP prints an uncaught
    // exception depends on the host's ini, and without one it goes to stdout.
    try {
        $publication = $lock($root . '/publication.lock', LOCK_EX);
        try {
            $assertPath($root . '/selected.json');
            $selector = json_decode((string) file_get_contents($root . '/selected.json'), true, flags: JSON_THROW_ON_ERROR);
            $id = $selector['generation'] ?? null;
            $former = $selector['former'] ?? null;
            $valid = static fn(mixed $generation): bool => is_string($generation) && preg_match('/\A[a-f0-9]{32}\z/D', $generation) === 1;
            if (!$valid($id) || ($former !== null && !$valid($former))) {
                throw new RuntimeException('Invalid controller generation selector.');
            }
            $entry = static fn(string $generation): string => $root . '/generations/' . $generation . '/scripts/dev-environment.php';
            // One byte for each run that ended on a fault since a release last accepted a handover.
            $unfinished = $root . '/unfinished';
            $assertPath($unfinished);
            if ($former !== null && is_file($entry($former)) && (!is_file($entry($id)) || (is_file($unfinished) && filesize($unfinished) >= 3))) {
                fwrite(STDERR, 'The development controller ' . $id . ' does not work. The one before it, ' . $former . ", takes its place.\n");
                [$id, $former] = [$former, $id];
                $replacement = $root . '/.selected.json';
                $assertPath($replacement);
                $mask = umask(0077);
                try {
                    $written = file_put_contents($replacement, json_encode(['generation' => $id, 'former' => $former], JSON_THROW_ON_ERROR));
                } finally {
                    umask($mask);
                }
                if ($written === false || !rename($replacement, $root . '/selected.json')) {
                    throw new RuntimeException('Cannot select the former controller generation.');
                }
                @unlink($unfinished);
            }
            $entrypoint = $entry($id);
            $assertPath($entrypoint);
            if (!is_file($entrypoint)) {
                throw new RuntimeException('Selected controller generation is incomplete.');
            }
            $lease = $lock($root . '/leases/' . $id . '.lock', LOCK_SH);
            // Global resources survive shutdown callbacks and object destructors; PHP
            // closes the stream during final resource cleanup when the invocation ends.
            $GLOBALS['baanderControllerGenerationLease'] = $lease;
            $GLOBALS['baanderControllerGeneration'] = ['root' => $root, 'id' => $id];
        } finally {
            fclose($publication);
        }
    } catch (RuntimeException|JsonException $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
    // An uncaught error and a fatal one reach this function as well. A run that a signal ended
    // without the controller's own doing does not. That one counts for nothing, as does a run that
    // ended in order but handed no release over, because it did not show that this controller can.
    register_shutdown_function(static function () use ($unfinished): void {
        $end = $GLOBALS['baanderControllerEnd'] ?? null;
        if ($end === null) {
            @file_put_contents($unfinished, '.', FILE_APPEND);
        } elseif ($end === 'accepted' && is_file($unfinished)) {
            @unlink($unfinished);
        }
    });
    global $argv, $argc;
    require $entrypoint;
})();
