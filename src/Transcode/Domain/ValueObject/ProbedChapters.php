<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

final class ProbedChapters
{
    private const int LIMIT = 1000;

    /**
     * FFprobe's chapters on a timeline that begins at `$origin` and lasts `$duration` seconds: in the order of time,
     * without those that have no length or lie outside of it.
     *
     * @return list<array{start: float, end: float, title: string}>
     */
    public static function normalize(mixed $chapters, float $origin, float $duration): array
    {
        if (!is_array($chapters) || !is_finite($duration) || $duration <= 0.0) {
            return [];
        }
        $result = [];
        foreach (array_slice($chapters, 0, self::LIMIT) as $chapter) {
            if (!is_array($chapter)) {
                continue;
            }
            $start = self::timestamp($chapter['start_time'] ?? null);
            $end = self::timestamp($chapter['end_time'] ?? null);
            if ($start === null || $end === null || $end <= $start || $end <= $origin || $start - $origin >= $duration) {
                continue;
            }
            $result[] = [
                'start' => max(0.0, $start - $origin),
                'end' => min($duration, $end - $origin),
                'title' => is_string($chapter['tags']['title'] ?? null) ? $chapter['tags']['title'] : '',
            ];
        }
        usort($result, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);

        return $result;
    }

    private static function timestamp(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }
}
