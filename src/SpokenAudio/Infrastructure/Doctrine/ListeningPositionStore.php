<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;
use App\SpokenAudio\Domain\ValueObject\ListeningPlace;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use App\SpokenAudio\Domain\ValueObject\MemberPosition;
use App\SpokenAudio\Infrastructure\Doctrine\Query\AudiobookRows;
use App\SpokenAudio\Infrastructure\Doctrine\Query\PodcastRows;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL where DQL has no form: for lock modes other than FOR UPDATE and for the upsert.
 *
 * @phpstan-import-type ListeningRow from AudiobookRows
 */
#[AsAlias(ListeningPositionStoreInterface::class)]
final readonly class ListeningPositionStore implements ListeningPositionStoreInterface
{
    public function __construct(private Connection $connection) {}

    /**
     * FOR SHARE, because an account deletion holds the account FOR NO KEY UPDATE while it collects
     * the member's positions. FOR KEY SHARE passes that lock: the deletion would hold a position
     * that this transaction waits for, and then wait for the account.
     */
    #[\Override]
    public function holdMember(Uuid $member): bool
    {
        return $this->transaction()->fetchOne('SELECT 1 FROM users WHERE id = :id FOR SHARE', ['id' => $member->toString()]) !== false;
    }

    /** FOR KEY SHARE, the mode of the foreign-key check: it lets an import describe the book, and stops one that moves files. */
    #[\Override]
    public function holdBook(PublicId $book, LibraryReadScope $scope): ?Uuid
    {
        return $this->hold('audiobooks', $book, $scope);
    }

    #[\Override]
    public function holdEpisode(PublicId $episode, LibraryReadScope $scope): ?Uuid
    {
        return $this->hold('podcast_episodes', $episode, $scope);
    }

    private function hold(string $table, PublicId $id, LibraryReadScope $scope): ?Uuid
    {
        $row = $this->transaction()->fetchAssociative("SELECT id, library_id FROM {$table} WHERE public_id = :id FOR KEY SHARE", ['id' => $id->toString()]);

        return $row === false || !$scope->allows(Uuid::fromString($row['library_id'])) ? null : Uuid::fromString($row['id']);
    }

    #[\Override]
    public function record(Uuid $member, ListenedItem $item, ListeningPlace $place, DateTimeImmutable $observedAt, bool $starts): void
    {
        $column = self::column($item);
        $this->transaction()->executeStatement(
            <<<SQL
                INSERT INTO listening_positions AS stored (id, user_id, {$column}, audiobook_file_id, offset_ms, time_ms, observed_at)
                SELECT :id, :member, :item, (SELECT file.id FROM audiobook_files file WHERE file.public_id = :file), :offset, :time, :observed
                WHERE :starts OR EXISTS (
                    SELECT 1 FROM listening_positions started
                    WHERE started.user_id = :member AND started.{$column} = :item AND started.time_ms IS NOT NULL
                )
                ON CONFLICT (user_id, {$column}) DO UPDATE
                SET audiobook_file_id = EXCLUDED.audiobook_file_id,
                    offset_ms = EXCLUDED.offset_ms,
                    time_ms = EXCLUDED.time_ms,
                    observed_at = EXCLUDED.observed_at,
                    finished_at = NULL
                WHERE stored.observed_at IS NULL OR EXCLUDED.observed_at > stored.observed_at
                SQL,
            [
                'id' => Uuid::v7()->toString(),
                'member' => $member->toString(),
                'item' => $item->id->toString(),
                'file' => $item->isEpisode ? null : $place->file,
                'offset' => $place->offset,
                'time' => $place->time,
                'observed' => $observedAt,
                'starts' => $starts,
            ],
            ['offset' => Types::BIGINT, 'time' => Types::BIGINT, 'observed' => Types::DATETIME_IMMUTABLE, 'starts' => Types::BOOLEAN],
        );
    }

    #[\Override]
    public function finish(Uuid $member, ListenedItem $item, DateTimeImmutable $at): void
    {
        $this->clear($member, $item, $at, $at);
    }

    #[\Override]
    public function reset(Uuid $member, ListenedItem $item, DateTimeImmutable $at): void
    {
        $this->clear($member, $item, $at, null);
    }

    private function clear(Uuid $member, ListenedItem $item, DateTimeImmutable $observedAt, ?DateTimeImmutable $finishedAt): void
    {
        $column = self::column($item);
        $this->transaction()->executeStatement(
            <<<SQL
                INSERT INTO listening_positions AS stored (id, user_id, {$column}, observed_at, finished_at)
                VALUES (:id, :member, :item, :observed, :finished)
                ON CONFLICT (user_id, {$column}) DO UPDATE
                SET audiobook_file_id = NULL, offset_ms = NULL, time_ms = NULL,
                    observed_at = EXCLUDED.observed_at,
                    finished_at = EXCLUDED.finished_at
                WHERE stored.observed_at IS NULL OR EXCLUDED.observed_at > stored.observed_at
                SQL,
            [
                'id' => Uuid::v7()->toString(),
                'member' => $member->toString(),
                'item' => $item->id->toString(),
                'observed' => $observedAt,
                'finished' => $finishedAt,
            ],
            ['observed' => Types::DATETIME_IMMUTABLE, 'finished' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function setSpeed(Uuid $member, Uuid $book, ?ListeningSpeed $speed): void
    {
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO listening_positions (id, user_id, audiobook_id, speed)
                VALUES (:id, :member, :book, :speed)
                ON CONFLICT (user_id, audiobook_id) DO UPDATE SET speed = EXCLUDED.speed
                SQL,
            ['id' => Uuid::v7()->toString(), 'member' => $member->toString(), 'book' => $book->toString(), 'speed' => $speed?->hundredths],
            ['speed' => Types::SMALLINT],
        );
    }

    #[\Override]
    public function find(Uuid $member, ListenedItem $item, BookTimeline $timeline): ListeningState
    {
        /** @var ListeningRow|false $row */
        $row = $this->connection->fetchAssociative(
            $item->isEpisode
                ? 'SELECT ' . PodcastRows::LISTENING_COLUMNS . ' FROM podcast_episodes episode ' . PodcastRows::LISTENING . ' WHERE episode.id = :item'
                : 'SELECT ' . AudiobookRows::LISTENING_COLUMNS . ' FROM listening_positions listening'
                    . ' LEFT JOIN audiobook_files place_file ON place_file.id = listening.audiobook_file_id'
                    . ' WHERE listening.user_id = :member AND listening.audiobook_id = :item',
            ['member' => $member->toString(), 'item' => $item->id->toString()],
        );

        return $row === false ? new ListeningState() : AudiobookRows::listening($row, $timeline);
    }

    /**
     * The books come first, as in a report, and FOR UPDATE, which waits for a report that holds one: no
     * position is added while they are held. The positions follow in the order of the books, in which
     * an account deletion locks those of its member.
     */
    #[\Override]
    public function holdOf(array $books): array
    {
        if ($books === []) {
            return [];
        }
        $connection = $this->transaction();
        $parameters = ['books' => $books];
        $types = ['books' => ArrayParameterType::STRING];
        $connection->executeQuery('SELECT 1 FROM audiobooks WHERE id IN (:books) ORDER BY id FOR UPDATE', $parameters, $types)->free();

        return array_map(static fn (array $row): MemberPosition => new MemberPosition(
            $row['id'],
            $row['user_id'],
            $row['audiobook_id'],
            $row['audiobook_file_id'],
            $row['offset_ms'],
            $row['time_ms'],
            $row['observed_at'] === null ? null : new DateTimeImmutable($row['observed_at']),
            $row['finished_at'] === null ? null : new DateTimeImmutable($row['finished_at']),
            $row['speed'] === null ? null : new ListeningSpeed($row['speed']),
        ), $connection->fetchAllAssociative(
            <<<'SQL'
                SELECT id, user_id, audiobook_id, audiobook_file_id, offset_ms, time_ms, observed_at, finished_at, speed
                FROM listening_positions
                WHERE audiobook_id IN (:books)
                ORDER BY audiobook_id, user_id
                FOR UPDATE
                SQL,
            $parameters,
            $types,
        ));
    }

    /** The dropped ones go first: a changed one may take the place of one in the unique key. */
    #[\Override]
    public function rewrite(array $changed, array $dropped): void
    {
        $connection = $this->transaction();
        if ($dropped !== []) {
            $connection->executeStatement('DELETE FROM listening_positions WHERE id IN (:ids)', ['ids' => array_column($dropped, 'id')], ['ids' => ArrayParameterType::STRING]);
        }
        foreach ($changed as $position) {
            $connection->executeStatement(
                <<<'SQL'
                    UPDATE listening_positions
                    SET audiobook_id = :book, audiobook_file_id = :file, offset_ms = :offset, time_ms = :time,
                        observed_at = :observed, finished_at = :finished, speed = :speed
                    WHERE id = :id
                    SQL,
                [
                    'id' => $position->id,
                    'book' => $position->book,
                    'file' => $position->file,
                    'offset' => $position->offset,
                    'time' => $position->time,
                    'observed' => $position->observedAt,
                    'finished' => $position->finishedAt,
                    'speed' => $position->speed?->hundredths,
                ],
                [
                    'offset' => Types::BIGINT,
                    'time' => Types::BIGINT,
                    'observed' => Types::DATETIME_IMMUTABLE,
                    'finished' => Types::DATETIME_IMMUTABLE,
                    'speed' => Types::SMALLINT,
                ],
            );
        }
    }

    private static function column(ListenedItem $item): string
    {
        return $item->isEpisode ? 'podcast_episode_id' : 'audiobook_id';
    }

    private function transaction(): Connection
    {
        return $this->connection->isTransactionActive()
            ? $this->connection
            : throw new LogicException('Listening positions are written inside the transaction that holds their member and their book or episode.');
    }
}
