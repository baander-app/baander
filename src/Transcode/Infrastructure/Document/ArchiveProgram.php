<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Document;

use App\Transcode\Application\Port\Document\DocumentOutcome;
use RuntimeException;

/** Runs `baander-comic`, which lists and unpacks the archives that comics and books are, by the numbers of their entries. */
final class ArchiveProgram
{
    /** Callers hold the list in memory. 10,000 names of the 1,024 bytes that the program prints at most take 21 MiB. */
    private const int LIST_BYTES = 24 * 1024 ** 2;

    /**
     * Writes a line for each file into `$file`. A list that is too long to be read is a limit that the archive reached.
     *
     * @param null|callable(): bool $continue
     *
     * @return DocumentOutcome|null null when `$continue` stopped the program
     */
    public static function list(string $path, string $scratch, string $file, int $seconds, ?callable $continue = null): ?DocumentOutcome
    {
        $outcome = self::run($path, $scratch, ['list', $path, $file], $seconds, $continue);
        clearstatcache(true, $file);
        return $outcome === DocumentOutcome::Done && filesize($file) > self::LIST_BYTES ? DocumentOutcome::LimitReached : $outcome;
    }

    /**
     * Writes each entry, or its first `$bytes`, as a file of its number. What the archive does not give is missing.
     *
     * @param non-empty-list<int>   $numbers  ascending
     * @param null|callable(): bool $continue
     *
     * @return DocumentOutcome|null null when `$continue` stopped the program
     */
    public static function extract(string $path, string $scratch, string $folder, int $bytes, array $numbers, int $seconds, ?callable $continue = null): ?DocumentOutcome
    {
        return self::run($path, $scratch, ['extract', $path, $folder, (string) $bytes, self::ranges($numbers)], $seconds, $continue);
    }

    /**
     * As the program takes them, with a hyphen for numbers that follow one another.
     *
     * @param non-empty-list<int> $numbers
     */
    private static function ranges(array $numbers): string
    {
        $ranges = [];
        foreach ($numbers as $number) {
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1] === $number - 1) {
                $ranges[$last][1] = $number;
            } else {
                $ranges[] = [$number, $number];
            }
        }
        $texts = array_map(static fn(array $range): string => implode('-', array_unique($range)), $ranges);

        return implode(',', $texts);
    }

    /**
     * @param list<string>          $arguments
     * @param null|callable(): bool $continue
     */
    private static function run(string $path, string $scratch, array $arguments, int $seconds, ?callable $continue): ?DocumentOutcome
    {
        $stopped = false;
        $result = ConfinedProgram::run($path, $scratch, ['baander-comic', ...$arguments], $seconds, static function () use ($continue, &$stopped): bool {
            $stopped = $stopped || ($continue !== null && !$continue());

            return !$stopped;
        });

        return $stopped ? null : ConfinedProgram::outcome($result) ?? match ($result['code']) {
            0 => DocumentOutcome::Done,
            1 => DocumentOutcome::Damaged,
            3 => DocumentOutcome::Encrypted,
            4 => DocumentOutcome::LimitReached,
            default => ConfinedProgram::isCrash($result['code'])
                ? DocumentOutcome::Damaged
                : throw new RuntimeException('The reader of archives failed: ' . trim($result['error'])),
        };
    }
}
