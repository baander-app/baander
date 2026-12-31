<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book;

use RuntimeException;
use Throwable;

/**
 * Reads what the reader of books wrote. A book could have taken the reader over, so its lines are taken one by
 * one and none is longer or more than an honest answer: 4 MiB of JSON can grow to 230 MiB of arrays, which would
 * end the process that reads them, and in the media worker playback with it.
 */
final class Answers
{
    /**
     * @param int $lines the most that an honest answer has
     * @param int $bytes the longest of them
     *
     * @return iterable<int, mixed> the value of each line
     */
    public static function lines(string $file, int $lines, int $bytes): iterable
    {
        $handle = self::open($file);
        try {
            for ($number = 0; ($line = fgets($handle, $bytes + 1)) !== false; ++$number) {
                if ($number >= $lines) {
                    throw self::refusal();
                }
                yield $number => self::value($line);
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return resource */
    public static function open(string $file): mixed
    {
        return @fopen($file, 'rb') ?: throw self::refusal();
    }

    /** @param string $line with its end, without which it was too long */
    public static function value(string $line): mixed
    {
        $value = str_ends_with($line, "\n") ? json_decode($line, true) : null;

        return $value === null && $line !== "null\n" ? throw self::refusal() : $value;
    }

    public static function refusal(?Throwable $reason = null): RuntimeException
    {
        return new RuntimeException('The reader of books gave an answer that no book can have.', previous: $reason);
    }
}
