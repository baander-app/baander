<?php

declare(strict_types=1);

namespace App\Catalog\Domain\ValueObject;

/**
 * The revision of a disc backup's confirmed title table. A probe or a presentation taken from an
 * earlier revision no longer describes the disc, while the titles keep their Video identities.
 * Times are rounded to milliseconds because the table crosses JSON and jsonb, which may print a
 * float another way than it was read.
 */
final class DiscSourceRevision
{
    /** @param array{format: string, titles: list<array{key: string, number: int, duration: float|int, chapters: list<array{number: int, start: float|int, end: float|int}>}>} $metadata */
    public static function of(array $metadata): string
    {
        $titles = array_map(
            static fn (array $title): array => [
                $title['key'],
                $title['number'],
                self::seconds($title['duration']),
                array_map(
                    static fn (array $chapter): array => [$chapter['number'], self::seconds($chapter['start']), self::seconds($chapter['end'])],
                    $title['chapters'],
                ),
            ],
            $metadata['titles'],
        );
        usort($titles, static fn (array $left, array $right): int => strcmp($left[0], $right[0]));

        return hash('sha256', json_encode([$metadata['format'], $titles], JSON_THROW_ON_ERROR));
    }

    private static function seconds(float|int $seconds): string
    {
        return sprintf('%.3F', $seconds);
    }
}
