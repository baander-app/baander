<?php

declare(strict_types=1);

namespace App\Lyrics\Infrastructure\Doctrine\Repository;

use App\Lyrics\Application\Command\BulkFetchLyricsCommand;
use App\Lyrics\Application\Command\FetchLyricsCommand;
use App\Lyrics\Application\Port\LyricsAdminPortInterface;
use App\Lyrics\Application\Port\QueuedLyricsFetchesInterface;
use App\Lyrics\Domain\Model\Lyrics;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final class LyricsAdminRepository implements LyricsAdminPortInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly QueuedLyricsFetchesInterface $queuedFetches,
    ) {
    }

    public function getCoverage(): array
    {
        $conn = $this->entityManager->getConnection();

        // A song's own lyrics go before a provider's, so each song counts under the source it shows.
        /** @var list<array{source: string|null, count: int|string}> $rows */
        $rows = $conn->fetchAllAssociative(
            <<<'SQL'
                SELECT CASE WHEN s.lyrics <> '' THEN :library ELSE l.source END AS source, COUNT(*) AS count
                FROM songs s
                LEFT JOIN lyrics l ON l.song_id = s.id
                GROUP BY 1
                ORDER BY count DESC, source
                SQL,
            ['library' => Lyrics::SOURCE_LIBRARY],
        );

        $bySource = [];
        $tracksWithoutLyrics = 0;
        foreach ($rows as $row) {
            if ($row['source'] === null) {
                $tracksWithoutLyrics = (int) $row['count'];
            } else {
                $bySource[$row['source']] = (int) $row['count'];
            }
        }
        $tracksWithLyrics = array_sum($bySource);
        $totalTracks = $tracksWithLyrics + $tracksWithoutLyrics;

        $coveragePercentage = $totalTracks > 0
            ? round(($tracksWithLyrics / $totalTracks) * 100, 2)
            : 0.0;

        // Ensure float type even when round returns int
        $coveragePercentage = (float) $coveragePercentage;

        return [
            'totalTracks' => $totalTracks,
            'tracksWithLyrics' => $tracksWithLyrics,
            'tracksWithoutLyrics' => $tracksWithoutLyrics,
            'coveragePercentage' => $coveragePercentage,
            'bySource' => $bySource,
        ];
    }

    public function getSyncStatus(): array
    {
        $conn = $this->entityManager->getConnection();
        $jobs = ['names' => self::jobNames()];
        $types = ['names' => ArrayParameterType::STRING];

        $row = $conn->fetchAssociative(
            "SELECT COUNT(*) FILTER (WHERE created_at >= :since) AS recent,
                    COUNT(*) FILTER (WHERE status = 'failed') AS failed,
                    COUNT(*) FILTER (WHERE status = 'finished') AS finished,
                    MAX(created_at) AS last_created_at
             FROM job_monitors
             WHERE name IN (:names)",
            $jobs + ['since' => new \DateTimeImmutable('-7 days')],
            $types + ['since' => Types::DATETIME_IMMUTABLE],
        );

        $lastCreatedAt = $row['last_created_at'] ?? null;

        return [
            'lastSyncAt' => is_string($lastCreatedAt)
                ? (new \DateTimeImmutable($lastCreatedAt))->format(\DateTimeInterface::ATOM)
                : null,
            'recentJobs' => (int) ($row['recent'] ?? 0),
            'failedJobs' => (int) ($row['failed'] ?? 0),
            'completedJobs' => (int) ($row['finished'] ?? 0),
            'latestRun' => $this->queuedFetches->latestRun()?->toArray(),
        ];
    }

    /**
     * The lyrics jobs by the short class name the job monitor stores as the job name.
     *
     * @return list<string>
     */
    private static function jobNames(): array
    {
        return array_map(
            static fn (string $class): string => substr($class, (int) strrpos($class, '\\') + 1),
            [BulkFetchLyricsCommand::class, FetchLyricsCommand::class],
        );
    }
}
