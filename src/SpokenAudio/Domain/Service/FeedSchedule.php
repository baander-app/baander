<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use DateTimeImmutable;

/** When a feed is read next. */
final readonly class FeedSchedule
{
    private const int HOUR = 3600;
    private const int DAY = 86_400;

    /** A feed that answers 404 for as long is asked no more. */
    public const int NOT_FOUND_DAYS = 30;

    /** @param ?DateTimeImmutable $newest when the newest episode came out */
    public static function afterReading(DateTimeImmutable $now, ?DateTimeImmutable $newest, string $feed): DateTimeImmutable
    {
        $age = $newest === null ? PHP_INT_MAX : $now->getTimestamp() - $newest->getTimestamp();

        return self::in(match (true) {
            $age <= 30 * self::DAY => self::HOUR,
            $age <= 180 * self::DAY => 6 * self::HOUR,
            default => self::DAY,
        }, $now, $feed);
    }

    /** @param int $failures in a row, this one counted */
    public static function afterFailure(DateTimeImmutable $now, int $failures, string $feed): DateTimeImmutable
    {
        return self::in(min(self::DAY, self::HOUR * 2 ** min(5, max(0, $failures - 1))), $now, $feed);
    }

    /** Up to a tenth later, always the same for one feed, so that those that were added together do not stay in step. */
    private static function in(int $seconds, DateTimeImmutable $now, string $feed): DateTimeImmutable
    {
        $later = intdiv($seconds * (crc32($feed) % 101), 1000);

        return $now->modify('+' . ($seconds + $later) . ' seconds');
    }
}
