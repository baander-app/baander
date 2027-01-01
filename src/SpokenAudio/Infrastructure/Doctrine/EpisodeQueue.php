<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\DTO\EpisodeToFetch;
use App\SpokenAudio\Application\DTO\KeptEpisode;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Application\Query\EpisodeFile;
use App\SpokenAudio\Domain\ValueObject\FileFailure;
use App\SpokenAudio\Domain\ValueObject\FileState;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because a turn is taken and given back in one statement each. Each of them names the address with which the turn
 * began, since the feed can have another one for the file by now.
 */
#[AsAlias(EpisodeQueueInterface::class)]
final readonly class EpisodeQueue implements EpisodeQueueInterface
{
    private const int MOST_ATTEMPTS = 3;

    private const string TURN = "episode_id = :episode AND address = :address AND state = 'fetching'";

    public function __construct(private Connection $connection) {}

    #[\Override]
    public function fileOf(PublicId $episode, LibraryReadScope $scope): ?EpisodeFile
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT episode.library_id, listed.state, listed.failure, listed.part_bytes, COALESCE(CAST(listed.part ->> 'total' AS bigint), listed.size) AS size
                FROM podcast_episodes episode LEFT JOIN podcast_enclosures listed ON listed.episode_id = episode.id
                WHERE episode.public_id = :episode
                SQL,
            ['episode' => $episode->toString()],
        );
        if ($row === false || !$scope->allows(Uuid::fromString($row['library_id']))) {
            return null;
        }
        // That of an episode from a folder is always here.
        $state = $row['state'] === null ? FileState::Kept : FileState::from($row['state']);
        $isOnItsWay = $state === FileState::Asked || $state === FileState::Fetching;

        return new EpisodeFile(
            $state,
            $isOnItsWay && $row['size'] > 0 ? min(99, intdiv(100 * $row['part_bytes'], $row['size'])) : null,
            $row['failure'] === null ? null : FileFailure::from($row['failure']),
        );
    }

    #[\Override]
    public function ask(PublicId $episode, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                UPDATE podcast_enclosures SET
                    state = CASE WHEN state = 'fetching' THEN state ELSE 'asked' END, is_wanted = TRUE, asked_at = :now, attempts = 0, failure = NULL
                WHERE episode_id = (SELECT id FROM podcast_episodes WHERE public_id = :episode) AND state <> 'kept'
                SQL,
            ['episode' => $episode->toString(), 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function begin(DateTimeImmutable $now): ?EpisodeToFetch
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                UPDATE podcast_enclosures listed SET state = 'fetching', turned_at = :now
                FROM podcast_episodes episode
                WHERE episode.id = listed.episode_id AND listed.episode_id = (
                    SELECT episode_id FROM podcast_enclosures WHERE state IN ('asked', 'fetching')
                    ORDER BY is_wanted DESC, turned_at NULLS FIRST, asked_at, episode_id LIMIT 1 FOR NO KEY UPDATE SKIP LOCKED
                )
                RETURNING listed.episode_id, episode.public_id, episode.library_id, listed.show_id, listed.address, listed.size, listed.is_wanted,
                    listed.is_undivided, listed.part, listed.part_bytes
                SQL,
            ['now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return $row === false ? null : new EpisodeToFetch(
            episode: Uuid::fromString($row['episode_id']),
            publicId: PublicId::fromString($row['public_id']),
            library: Uuid::fromString($row['library_id']),
            show: Uuid::fromString($row['show_id']),
            address: $row['address'],
            size: $row['size'],
            isWanted: $row['is_wanted'],
            isUndivided: $row['is_undivided'],
            part: $row['part'] === null ? null : json_decode($row['part'], true, flags: JSON_THROW_ON_ERROR),
            partBytes: $row['part_bytes'],
        );
    }

    #[\Override]
    public function progress(EpisodeToFetch $turn, int $bytes): void
    {
        $this->connection->executeStatement('UPDATE podcast_enclosures SET part_bytes = :bytes WHERE ' . self::TURN, ['bytes' => $bytes, ...self::of($turn)]);
    }

    #[\Override]
    public function pause(EpisodeToFetch $turn, #[\SensitiveParameter] array $part, int $bytes, bool $isUndivided, bool $isInVain): bool
    {
        if ($isInVain) {
            return $this->end($turn, FileFailure::TooSlow, false, $part, $bytes, $isUndivided);
        }

        return $this->connection->executeStatement(
            "UPDATE podcast_enclosures SET state = 'asked', attempts = 0, part = :part, part_bytes = :bytes, is_undivided = is_undivided OR :undivided WHERE " . self::TURN,
            ['part' => $part, 'bytes' => $bytes, 'undivided' => $isUndivided, ...self::of($turn)],
            ['part' => Types::JSON, 'undivided' => Types::BOOLEAN],
        ) > 0;
    }

    #[\Override]
    public function fail(EpisodeToFetch $turn, FileFailure $reason, bool $isForGood): bool
    {
        return $this->end($turn, $reason, $isForGood, $turn->part, $turn->partBytes, false);
    }

    /**
     * @param ?array{url: string, etag: ?string, modified: ?string, total: ?int} $part
     *
     * @return bool whether the file is still asked for
     */
    private function end(EpisodeToFetch $turn, FileFailure $reason, bool $isForGood, #[\SensitiveParameter] ?array $part, int $bytes, bool $isUndivided): bool
    {
        $isLast = 'CAST(:final AS boolean) OR attempts + 1 >= :most';
        $state = $this->connection->fetchOne(
            <<<SQL
                UPDATE podcast_enclosures SET
                    attempts = attempts + 1,
                    state = CASE WHEN {$isLast} THEN 'failed' ELSE 'asked' END,
                    failure = CASE WHEN {$isLast} THEN CAST(:reason AS text) END,
                    part = CASE WHEN {$isLast} THEN NULL ELSE CAST(:part AS jsonb) END,
                    part_bytes = CASE WHEN {$isLast} THEN 0 ELSE CAST(:bytes AS bigint) END,
                    is_undivided = is_undivided OR :undivided
                WHERE 
                SQL . self::TURN . ' RETURNING state',
            [
                'final' => $isForGood, 'most' => self::MOST_ATTEMPTS, 'reason' => $reason->value, 'part' => $part, 'bytes' => $bytes, 'undivided' => $isUndivided,
                ...self::of($turn),
            ],
            ['final' => Types::BOOLEAN, 'most' => Types::INTEGER, 'part' => Types::JSON, 'undivided' => Types::BOOLEAN],
        );

        return $state === 'asked';
    }

    #[\Override]
    public function askAgain(DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            "UPDATE podcast_enclosures SET state = 'asked', asked_at = :now, attempts = 0, failure = NULL WHERE state = 'failed' AND failure = :reason",
            ['now' => $now, 'reason' => FileFailure::StorageFull->value],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function isWaiting(): bool
    {
        return $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM podcast_enclosures WHERE state IN ('asked', 'fetching'))");
    }

    #[\Override]
    public function libraries(): array
    {
        return array_map(Uuid::fromString(...), $this->connection->fetchFirstColumn('SELECT DISTINCT library_id FROM podcast_feeds'));
    }

    #[\Override]
    public function withoutFile(array $episodes): array
    {
        return $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT file.episode FROM jsonb_array_elements_text(CAST(:episodes AS jsonb)) AS file (episode)
                WHERE NOT EXISTS (
                    SELECT 1 FROM podcast_episodes episode JOIN podcast_enclosures listed ON listed.episode_id = episode.id
                    WHERE episode.public_id = file.episode AND listed.state IN ('asked', 'fetching', 'kept')
                )
                SQL,
            ['episodes' => $episodes],
            ['episodes' => Types::JSON],
        );
    }

    #[\Override]
    public function keep(EpisodeToFetch $turn, DateTimeImmutable $now): bool
    {
        return $this->connection->executeStatement(
            "UPDATE podcast_enclosures SET state = 'kept', kept_at = :now, attempts = 0, part = NULL, part_bytes = 0 WHERE " . self::TURN,
            ['now' => $now, ...self::of($turn)],
            ['now' => Types::DATETIME_IMMUTABLE],
        ) > 0;
    }

    #[\Override]
    public function bytesHeld(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COALESCE(sum(listed.part_bytes), 0) + COALESCE(sum(episode.size), 0) FROM podcast_enclosures listed JOIN podcast_episodes episode ON episode.id = listed.episode_id'
            . " WHERE listed.state = 'kept' OR listed.part_bytes > 0",
        );
    }

    #[\Override]
    public function findKept(PublicId $episode): ?KeptEpisode
    {
        $row = $this->connection->fetchAssociative(
            'SELECT episode.id, episode.library_id, episode.size, episode.path FROM podcast_episodes episode JOIN podcast_enclosures listed ON listed.episode_id = episode.id'
            . " WHERE episode.public_id = :episode AND listed.state = 'kept'",
            ['episode' => $episode->toString()],
        );

        return $row === false ? null : self::kept($row);
    }

    #[\Override]
    public function firstToGo(DateTimeImmutable $now): ?KeptEpisode
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT episode.id, episode.library_id, episode.size, episode.path
                FROM podcast_enclosures listed
                JOIN podcast_episodes episode ON episode.id = listed.episode_id
                LEFT JOIN LATERAL (SELECT max(observed_at) AS at FROM listening_positions WHERE podcast_episode_id = episode.id) heard ON TRUE
                WHERE listed.state = 'kept' AND (heard.at IS NULL OR heard.at < CAST(:now AS timestamptz) - INTERVAL '1 day')
                    AND (NOT listed.is_wanted OR listed.kept_at < CAST(:now AS timestamptz) - INTERVAL '1 hour')
                ORDER BY GREATEST(heard.at, listed.kept_at), episode.id
                LIMIT 1
                SQL,
            ['now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return $row === false ? null : self::kept($row);
    }

    /** @param array<string, mixed> $row */
    private static function kept(array $row): KeptEpisode
    {
        return new KeptEpisode(Uuid::fromString($row['id']), Uuid::fromString($row['library_id']), $row['size'], $row['path']);
    }

    #[\Override]
    public function release(Uuid $episode, DateTimeImmutable $now): ?string
    {
        $of = ['episode' => $episode->toString()];
        $path = $this->connection->fetchOne('SELECT path FROM podcast_episodes WHERE id = :episode FOR NO KEY UPDATE', $of);
        $released = $this->connection->executeStatement("UPDATE podcast_enclosures SET state = 'none', is_wanted = FALSE WHERE episode_id = :episode AND state = 'kept'", $of);
        if ($released === 0 || !is_string($path)) {
            return null;
        }
        // Its length stays, since it was measured, and so do its chapters and its picture.
        $this->connection->executeStatement(
            "UPDATE podcast_episodes SET condition = 'awaited', path = NULL, relative_path = '', hash = '', audio_hash = NULL, size = 0, updated_at = :now WHERE id = :episode",
            ['now' => $now, ...$of],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return $path;
    }

    /** @return array{episode: string, address: string} */
    private static function of(EpisodeToFetch $turn): array
    {
        return ['episode' => $turn->episode->toString(), 'address' => $turn->address];
    }
}
