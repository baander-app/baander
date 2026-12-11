<?php

declare(strict_types=1);

namespace Baander\Core;

/**
 * A worker unit's readiness record as a file on the pair's IPC volume: where its supervisor keeps
 * it, its size bound, and its bytes taken back out of the tar stream that
 * `docker container cp <container>:<path> -` writes. The operator's readiness check and the
 * deployment lifecycle both read the record through fromArchive().
 */
final class WorkerReadinessFile
{
    /** Where the unit recipe mounts the pair's IPC volume. */
    public const string IPC_DIRECTORY = '/run/baander-worker';
    public const int MAX_BYTES = 4096;
    private const int BLOCK = 512;

    /** The unit's record in the boot's directory under the IPC directory. */
    public static function path(string $ipcDirectory, string $bootId, string $unit): string
    {
        if (!str_starts_with($ipcDirectory, '/') || preg_match('/\A[0-9a-f]{32}\z/D', $bootId) !== 1 || preg_match('/\A[a-z]+\z/D', $unit) !== 1) {
            throw new \InvalidArgumentException('Worker readiness requires an absolute IPC directory, a boot identity and a unit.');
        }
        return rtrim($ipcDirectory, '/') . '/' . $bootId . '/' . self::fileName($unit);
    }

    public static function fileName(string $unit): string
    {
        return $unit . '-readiness.json';
    }

    /**
     * The record's bytes from a ustar stream that holds exactly the record: one header with a
     * valid checksum for a regular file named for the unit, with an empty prefix, owner-only
     * permissions and a size within MAX_BYTES; then the content; then only zero blocks, at
     * least two. Anything else is rejected, and nothing is extracted.
     */
    public static function fromArchive(string $archive, string $unit): string
    {
        $length = strlen($archive);
        if ($length < 2 * self::BLOCK || $length % self::BLOCK !== 0 || $length > self::BLOCK * (4 + intdiv(self::MAX_BYTES, self::BLOCK))) {
            throw new \RuntimeException('Worker readiness archive is not one bounded file.');
        }
        $header = substr($archive, 0, self::BLOCK);
        // The checksum sums the header with its own field read as eight spaces.
        $bytes = unpack('C*', substr_replace($header, '        ', 148, 8));
        if (self::octal($header, 148, 8) !== array_sum($bytes ?: []) || !in_array($header[156], ['0', "\0"], true)
            || rtrim(substr($header, 0, 100), "\0") !== self::fileName($unit) || trim(substr($header, 345, 155), "\0") !== '') {
            throw new \RuntimeException('Worker readiness archive does not hold the record as a regular file.');
        }
        $size = self::octal($header, 124, 12);
        if ($size > self::MAX_BYTES || (self::octal($header, 100, 8) & 0077) !== 0) {
            throw new \RuntimeException('Worker readiness record is oversized or open to other users.');
        }
        $end = self::BLOCK * (1 + intdiv($size + self::BLOCK - 1, self::BLOCK));
        if ($length < $end + 2 * self::BLOCK) {
            throw new \RuntimeException('Worker readiness archive ends before its record and end blocks.');
        }
        if (trim(substr($archive, self::BLOCK + $size), "\0") !== '') {
            throw new \RuntimeException('Worker readiness archive holds more than the record.');
        }
        return substr($archive, self::BLOCK, $size);
    }

    private static function octal(string $header, int $offset, int $length): int
    {
        $field = trim(substr($header, $offset, $length), " \0");
        if (preg_match('/\A[0-7]{1,11}\z/D', $field) !== 1) {
            throw new \RuntimeException('Worker readiness archive header is malformed.');
        }
        return (int) octdec($field);
    }
}
