<?php

declare(strict_types=1);

namespace Baander\Filesystem;

/** An advisory lock of the process that took it; the programs that process starts do not inherit it. */
final class FileLock
{
    /** @param resource|null $stream */
    private function __construct(private $stream) {}

    #[\NoDiscard]
    public static function acquire(string $path, bool $nonBlocking = true, bool $shared = false): self
    {
        PrivateDirectory::assertNoSymlinks($path);
        PrivateDirectory::ensure(dirname($path));
        $previousMask = umask(0077);
        try {
            $stream = @fopen($path, 'x+be');
        } finally {
            umask($previousMask);
        }
        if ($stream === false) {
            PrivateDirectory::assertNoSymlinks($path);
            $stream = @fopen($path, 'r+be');
        }
        if ($stream === false) {
            throw new \RuntimeException("Cannot open operation lock: {$path}");
        }
        try {
            clearstatcache(true, $path);
            $info = @lstat($path);
            $opened = fstat($stream);
            if ($info === false || $opened === false || ($info['mode'] & 0170000) !== 0100000
                || $info['dev'] !== $opened['dev'] || $info['ino'] !== $opened['ino']) {
                throw new \RuntimeException("Operation lock changed while opening: {$path}");
            }
            if (!flock($stream, ($shared ? LOCK_SH : LOCK_EX) | ($nonBlocking ? LOCK_NB : 0), $wouldBlock)) {
                throw new \RuntimeException('Wait for another operation on this instance to finish.', $wouldBlock === 1 ? 11 : 0);
            }

            return new self($stream);
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    #[\NoDiscard]
    public static function tryAcquire(string $path, bool $shared = false): ?self
    {
        try {
            return self::acquire($path, shared: $shared);
        } catch (\RuntimeException $error) {
            if ($error->getCode() !== 11) {
                throw $error;
            }
            return null;
        }
    }

    /**
     * The process that took the lock of a file, as the kernel lists it; null when that cannot be
     * told, as without procfs. It can have ended and left the lock to a process that got the stream.
     */
    public static function holder(string $path): ?int
    {
        clearstatcache(true, $path);
        $inode = @fileinode($path);
        $locks = $inode === false || !is_readable('/proc/locks') ? false : file('/proc/locks', FILE_IGNORE_NEW_LINES);
        foreach ($locks === false ? [] : $locks as $line) {
            // `1: FLOCK  ADVISORY  WRITE 1234 00:2f:5678 0 EOF`, without the lines of processes that wait.
            if (preg_match('/^\d+:\s+FLOCK\s+\S+\s+\S+\s+(\d+)\s+\S+:(\d+)\s/', $line, $field) === 1 && (int) $field[2] === $inode) {
                return (int) $field[1];
            }
        }
        return null;
    }

    /**
     * The open file that holds the lock. A process that gets it as a descriptor holds the lock as well.
     *
     * @return resource
     */
    public function stream()
    {
        return is_resource($this->stream) ? $this->stream : throw new \LogicException('This lock was released.');
    }

    public function release(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
