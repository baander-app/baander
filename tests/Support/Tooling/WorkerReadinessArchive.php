<?php

declare(strict_types=1);

namespace Baander\Tests\Tooling\Support;

use Baander\Core\WorkerReadinessFile;

/** A tar stream as `docker container cp <container>:<file> -` writes one file. */
final class WorkerReadinessArchive
{
    /** A ustar header for the unit's record, its content padded to whole blocks, and two zero blocks. */
    public static function of(string $unit, string $content, int $mode = 0600): string
    {
        $header = str_pad(WorkerReadinessFile::fileName($unit), 100, "\0") . sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", $mode, 33, 33, strlen($content), 1_796_000_000)
            . '        ' . '0' . str_repeat("\0", 100) . "ustar\0" . '00' . str_repeat("\0", 247);
        $blocks = intdiv(strlen($content) + 511, 512);
        return self::patched($header . str_pad($content, 512 * $blocks, "\0") . str_repeat("\0", 1024), 148, '        ');
    }

    /** The archive with header bytes replaced at an offset, and its checksum set for the new header unless told otherwise. */
    public static function patched(string $archive, int $offset, string $bytes, bool $checksum = true): string
    {
        $archive = substr_replace($archive, $bytes, $offset, strlen($bytes));
        if (!$checksum) {
            return $archive;
        }
        $header = substr_replace(substr($archive, 0, 512), '        ', 148, 8);
        $sum = array_sum(unpack('C*', $header) ?: []);
        return substr_replace($archive, sprintf("%06o\0 ", $sum), 148, 8);
    }
}
