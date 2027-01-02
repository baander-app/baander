<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FiledEntry;
use App\SpokenAudio\Application\DTO\RemovedEpisodes;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\Model\PodcastFeedState;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\ListedEpisode;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\PodcastEpisodeEntity;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL because a feed brings thousands of episodes, which one statement files together and DQL cannot take from a list. */
#[AsAlias(PodcastFeedStoreInterface::class)]
final readonly class PodcastFeedStore implements PodcastFeedStoreInterface
{
    /** Keeps the lock apart from the other advisory locks. */
    private const int SUBSCRIPTIONS_SEED = 20270101080000;

    private const string ENTRY = <<<'SQL'
        jsonb_to_recordset(CAST(:entries AS jsonb)) AS entry (
            id uuid, public_id text, title text, search_key text, published_at timestamptz, published_on date, date_source text,
            season integer, number integer, description text, guid text, length_ms bigint, key text, address text, type text, size bigint,
            place integer
        )
        SQL;

    private const array TYPES = [
        'read_at' => Types::DATETIME_IMMUTABLE,
        'next_read_at' => Types::DATETIME_IMMUTABLE,
        'failing_since' => Types::DATETIME_IMMUTABLE,
    ];

    public function __construct(private Connection $connection) {}

    #[\Override]
    public function find(Uuid $show): ?PodcastFeed
    {
        return $this->one('show_id = :show', ['show' => $show->toString()]);
    }

    #[\Override]
    public function findByAddress(Uuid $library, FeedAddress $address): ?PodcastFeed
    {
        return $this->one('library_id = :library AND address_digest = :digest', ['library' => $library->toString(), 'digest' => $address->digest()]);
    }

    #[\Override]
    public function add(PodcastFeed $feed): void
    {
        $state = $feed->getState();
        $this->connection->insert('podcast_feeds', [
            'show_id' => $state->showId->toString(),
            'library_id' => $state->libraryId->toString(),
            'added_by' => $state->addedBy?->toString(),
            'created_at' => $state->createdAt,
            ...self::row($state),
        ], ['created_at' => Types::DATETIME_IMMUTABLE, ...self::TYPES]);
    }

    #[\Override]
    public function save(PodcastFeed $feed): void
    {
        $this->connection->update('podcast_feeds', self::row($feed->getState()), ['show_id' => $feed->getShowId()->toString()], self::TYPES);
    }

    #[\Override]
    public function episodes(Uuid $show): array
    {
        return array_map(
            static fn (array $row): ListedEpisode => new ListedEpisode($row['id'], $row['key'], $row['address'], $row['title'], $row['published_on']),
            $this->connection->fetchAllAssociative(
                'SELECT episode.id, listed.key, listed.address, episode.title, episode.published_on FROM podcast_enclosures listed'
                . ' JOIN podcast_episodes episode ON episode.id = listed.episode_id WHERE listed.show_id = :show ORDER BY episode.id',
                ['show' => $show->toString()],
            ),
        );
    }

    #[\Override]
    public function file(PodcastFeed $feed, array $entries, DateTimeImmutable $now): void
    {
        $new = array_filter($entries, static fn (FiledEntry $filed): bool => $filed->episode === null);
        $known = array_diff_key($entries, $new);
        if ($new !== []) {
            $rows = array_map(static fn (FiledEntry $filed): array => self::entry($filed, new Uuid()->toString()), $new) |> array_values(...);
            $this->insertEpisodes($feed, $rows, $now);
            $this->fileEnclosures($feed, $rows);
        }
        if ($known !== []) {
            $rows = array_map(static fn (FiledEntry $filed): array => self::entry($filed, (string) $filed->episode), $known) |> array_values(...);
            $this->updateEpisodes($rows, $now);
            $this->fileEnclosures($feed, $rows);
        }
    }

    #[\Override]
    public function newest(Uuid $show): ?DateTimeImmutable
    {
        $at = $this->connection->fetchOne('SELECT max(published_at) FROM podcast_episodes WHERE show_id = :show', ['show' => $show->toString()]);

        return is_string($at) ? new DateTimeImmutable($at) : null;
    }

    #[\Override]
    public function askForNewest(Uuid $show, int $count, DateTimeImmutable $now): bool
    {
        return $this->connection->executeStatement(
            <<<'SQL'
                UPDATE podcast_enclosures SET state = 'asked', asked_at = :now
                WHERE state = 'none' AND kept_at IS NULL AND episode_id IN (
                    SELECT id FROM podcast_episodes WHERE show_id = :show ORDER BY published_at DESC, id DESC LIMIT :count
                )
                SQL,
            ['show' => $show->toString(), 'count' => $count, 'now' => $now],
            ['count' => Types::INTEGER, 'now' => Types::DATETIME_IMMUTABLE],
        ) > 0;
    }

    /** An advisory lock, as for the playlists of a member: a lock on the account's row would make sign-ins wait. */
    #[\Override]
    public function holdSubscriptions(Uuid $member): void
    {
        $this->connection->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(:member, ' . self::SUBSCRIPTIONS_SEED . '))', ['member' => $member->toString()])->free();
    }

    #[\Override]
    public function countOf(Uuid $member): int
    {
        return $this->connection->fetchOne('SELECT count(*) FROM podcast_feeds WHERE added_by = :member', ['member' => $member->toString()]);
    }

    #[\Override]
    public function due(DateTimeImmutable $now, int $most): array
    {
        return array_map(Uuid::fromString(...), $this->connection->fetchFirstColumn(
            'SELECT show_id FROM podcast_feeds WHERE next_read_at <= :now ORDER BY next_read_at LIMIT :most',
            ['now' => $now, 'most' => $most],
            ['now' => Types::DATETIME_IMMUTABLE, 'most' => Types::INTEGER],
        ));
    }

    #[\Override]
    public function makeDue(Uuid $library, DateTimeImmutable $now): array
    {
        return array_map(Uuid::fromString(...), $this->connection->fetchFirstColumn(
            'WITH feed AS (SELECT show_id FROM podcast_feeds WHERE library_id = :library ORDER BY show_id FOR NO KEY UPDATE)'
            . ' UPDATE podcast_feeds SET next_read_at = :now WHERE show_id IN (SELECT show_id FROM feed) RETURNING show_id',
            ['library' => $library->toString(), 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        ));
    }

    #[\Override]
    public function remove(Uuid $show): void
    {
        $this->connection->delete('podcast_feeds', ['show_id' => $show->toString()]);
    }

    #[\Override]
    public function withoutFeed(int $most): array
    {
        return array_map(
            static fn (array $row): array => [Uuid::fromString($row[0]), Uuid::fromString($row[1])],
            $this->connection->fetchAllNumeric(
                // The deletion of a library takes all its feeds first and holds a claim while it works.
                'SELECT show.library_id, show.id FROM podcast_shows show JOIN libraries library ON library.id = show.library_id AND library.kept'
                . " AND (library.claim_kind IS DISTINCT FROM 'delete' OR library.claim_expires_at < now())"
                . ' WHERE NOT EXISTS (SELECT 1 FROM podcast_feeds feed WHERE feed.show_id = show.id) ORDER BY show.id LIMIT :most',
                ['most' => $most],
                ['most' => Types::INTEGER],
            ),
        );
    }

    /** Who stores a place in an episode or a choice for a show holds the episode or the show, so the cascades wait for nobody. */
    #[\Override]
    public function lockSome(Uuid $show, int $most): ?\Closure
    {
        $of = ['show' => $show->toString()];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, public_id, cover_image_id FROM podcast_episodes WHERE id IN (SELECT id FROM podcast_episodes WHERE show_id = :show LIMIT :most) ORDER BY id FOR UPDATE',
            [...$of, 'most' => $most],
            ['most' => Types::INTEGER],
        );
        if ($rows === []) {
            $cover = $this->connection->fetchNumeric('SELECT cover_image_id FROM podcast_shows WHERE id = :show FOR UPDATE', $of);

            return $cover === false ? null : function () use ($of, $cover): RemovedEpisodes {
                $this->connection->executeStatement('DELETE FROM podcast_shows WHERE id = :show', $of);

                return new RemovedEpisodes([], self::images($cover));
            };
        }
        $episodes = ['episodes' => array_column($rows, 'id')];
        $types = ['episodes' => ArrayParameterType::STRING];

        return function () use ($rows, $episodes, $types): RemovedEpisodes {
            $this->connection->executeStatement(
                'DELETE FROM library_file_index known USING podcast_episodes episode WHERE episode.id IN (:episodes) AND known.library_id = episode.library_id AND known.path = episode.path',
                $episodes,
                $types,
            );
            $this->connection->executeStatement('DELETE FROM podcast_episodes WHERE id IN (:episodes)', $episodes, $types);

            return new RemovedEpisodes(array_column($rows, 'public_id'), self::images(array_column($rows, 'cover_image_id')));
        };
    }

    #[\Override]
    public function dropOldest(Uuid $show, int $most, int $atOnce): int
    {
        // Somebody who begins to listen to one of them locks it FOR KEY SHARE.
        $episodes = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT episode.id FROM podcast_episodes episode
                JOIN podcast_enclosures listed ON listed.episode_id = episode.id
                WHERE episode.show_id = :show AND episode.condition = 'awaited' AND listed.state IN ('none', 'failed')
                    AND NOT EXISTS (SELECT 1 FROM listening_positions heard WHERE heard.podcast_episode_id = episode.id)
                ORDER BY episode.published_at, episode.id
                LIMIT LEAST(:once, GREATEST(0, (SELECT count(*) FROM podcast_episodes WHERE show_id = :show) - :most))
                FOR UPDATE OF episode SKIP LOCKED
                SQL,
            ['show' => $show->toString(), 'most' => $most, 'once' => $atOnce],
            ['most' => Types::INTEGER, 'once' => Types::INTEGER],
        );
        if ($episodes !== []) {
            // A statement of its own also sees the places that were committed before the locks.
            $this->connection->executeStatement(
                <<<'SQL'
                    DELETE FROM podcast_episodes episode WHERE id IN (:episodes)
                        AND NOT EXISTS (SELECT 1 FROM listening_positions heard WHERE heard.podcast_episode_id = episode.id)
                    SQL,
                ['episodes' => $episodes],
                ['episodes' => ArrayParameterType::STRING],
            );
        }

        return count($episodes);
    }

    /** @param list<array<string, mixed>> $rows */
    private function insertEpisodes(PodcastFeed $feed, array $rows, DateTimeImmutable $now): void
    {
        $entry = self::ENTRY;
        $this->connection->executeStatement(
            <<<SQL
                INSERT INTO podcast_episodes (
                    id, public_id, show_id, library_id, relative_path, hash, size, condition, length_ms, tags, title, search_key, sort_key,
                    published_at, published_on, date_source, season, number, description, guid, described, locked_fields, created_at, updated_at
                )
                SELECT entry.id, entry.public_id, :show, :library, '', '', 0, :awaited, COALESCE(entry.length_ms, 0), '[]', entry.title, entry.search_key, :sort,
                    COALESCE(entry.published_at, CAST(:now AS timestamptz) - entry.place * INTERVAL '1 microsecond'), COALESCE(entry.published_on, CAST(:now AS timestamptz)::date), COALESCE(entry.date_source, :seen),
                    entry.season, entry.number, entry.description, entry.guid, '[]', '[]', :now, :now
                FROM {$entry}
                SQL,
            [
                'entries' => $rows,
                'show' => $feed->getShowId()->toString(),
                'library' => $feed->getLibraryId()->toString(),
                'awaited' => AudioCondition::Awaited->value,
                'seen' => DateSource::Seen->value,
                'sort' => PodcastEpisodeEntity::sortKey(''),
                'now' => $now,
            ],
            ['entries' => Types::JSON, 'now' => Types::DATETIME_IMMUTABLE],
        );
    }

    /** @param list<array<string, mixed>> $rows */
    private function updateEpisodes(array $rows, DateTimeImmutable $now): void
    {
        $entry = self::ENTRY;
        // A corrected field keeps its value. What the feed does not say can come from the file, and stays.
        $unless = static fn (EpisodeField $field, string $kept, string $new): string => "CASE WHEN episode.locked_fields @> '[\"{$field->value}\"]' THEN {$kept} ELSE {$new} END";
        $date = static fn (string $column): string => $unless(EpisodeField::Date, "episode.{$column}", "CASE WHEN entry.published_at IS NULL THEN episode.{$column} ELSE entry.{$column} END");
        $values = [
            'title' => $unless(EpisodeField::Title, 'episode.title', 'entry.title'),
            'search_key' => $unless(EpisodeField::Title, 'episode.search_key', 'entry.search_key'),
            'published_at' => $date('published_at'),
            'published_on' => $date('published_on'),
            'date_source' => $date('date_source'),
            'season' => $unless(EpisodeField::Season, 'episode.season', 'COALESCE(entry.season, episode.season)'),
            'number' => $unless(EpisodeField::Number, 'episode.number', 'COALESCE(entry.number, episode.number)'),
            'description' => $unless(EpisodeField::Description, 'episode.description', 'COALESCE(entry.description, episode.description)'),
            'guid' => 'entry.guid',
            // The length of a file that was here is measured, and that of a feed is not.
            'length_ms' => "CASE WHEN episode.condition = 'awaited' AND listed.kept_at IS NULL THEN COALESCE(entry.length_ms, episode.length_ms) ELSE episode.length_ms END",
        ];
        $names = array_keys($values);
        $columns = implode(', ', $names);
        $next = array_map(static fn (string $column, string $value): string => "{$value} AS {$column}", $names, $values)
            |> (static fn (array $list): string => implode(', ', $list));
        $of = static fn (string $row): string => array_map(static fn (string $column): string => "{$row}.{$column}", $names)
            |> (static fn (array $list): string => implode(', ', $list));
        $this->connection->executeStatement(
            <<<SQL
                UPDATE podcast_episodes episode SET ({$columns}, updated_at) = ({$of('next')}, :now)
                FROM (
                    SELECT episode.id, {$next}
                    FROM {$entry}
                    JOIN podcast_episodes episode ON episode.id = entry.id
                    JOIN podcast_enclosures listed ON listed.episode_id = episode.id
                ) next
                WHERE episode.id = next.id AND ({$of('episode')}) IS DISTINCT FROM ({$of('next')})
                SQL,
            ['entries' => $rows, 'now' => $now],
            ['entries' => Types::JSON, 'now' => Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * A file that is here stays when its address changes, since publishers change those often. One that could not be fetched
     * gets another try.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function fileEnclosures(PodcastFeed $feed, array $rows): void
    {
        $entry = self::ENTRY;
        $moved = 'listed.address IS DISTINCT FROM EXCLUDED.address';
        $this->connection->executeStatement(
            <<<SQL
                INSERT INTO podcast_enclosures AS listed (episode_id, show_id, key, address, type, size)
                SELECT entry.id, :show, entry.key, entry.address, entry.type, entry.size FROM {$entry}
                ON CONFLICT (episode_id) DO UPDATE SET
                    key = EXCLUDED.key, address = EXCLUDED.address, type = EXCLUDED.type, size = EXCLUDED.size,
                    state = CASE WHEN {$moved} AND listed.state = 'failed' THEN CASE WHEN listed.is_wanted THEN 'asked' ELSE 'none' END ELSE listed.state END,
                    failure = CASE WHEN {$moved} THEN NULL ELSE listed.failure END,
                    attempts = CASE WHEN {$moved} THEN 0 ELSE listed.attempts END,
                    part = CASE WHEN {$moved} THEN NULL ELSE listed.part END,
                    part_bytes = CASE WHEN {$moved} THEN 0 ELSE listed.part_bytes END,
                    is_undivided = listed.is_undivided AND NOT ({$moved})
                WHERE (listed.key, listed.address, listed.type, listed.size) IS DISTINCT FROM (EXCLUDED.key, EXCLUDED.address, EXCLUDED.type, EXCLUDED.size)
                SQL,
            ['entries' => $rows, 'show' => $feed->getShowId()->toString()],
            ['entries' => Types::JSON],
        );
    }

    /** @return array<string, mixed> */
    private static function entry(FiledEntry $filed, string $id): array
    {
        $entry = $filed->entry;
        $facts = $entry->facts;

        return [
            'id' => $id,
            'public_id' => $filed->episode === null ? new PublicId()->toString() : null,
            'title' => $facts->title,
            'search_key' => PodcastEpisodeEntity::searchKey($facts),
            'published_at' => $facts->date?->at->format('Y-m-d H:i:s.uP'),
            'published_on' => $facts->date?->day,
            'date_source' => $facts->date?->source->value,
            'season' => $facts->season,
            'number' => $facts->number,
            'description' => $facts->description,
            'guid' => $facts->guid,
            'length_ms' => $entry->length,
            'key' => $entry->key(),
            'address' => $entry->address,
            'type' => $entry->type,
            'size' => $entry->size,
            'place' => $filed->place,
        ];
    }

    /** @return array<string, mixed> what changes of a feed */
    private static function row(PodcastFeedState $state): array
    {
        return [
            'address' => $state->address->url,
            'address_digest' => $state->address->digest(),
            'picture' => $state->picture,
            'etag' => $state->etag,
            'modified' => $state->modified,
            'read_at' => $state->readAt,
            'next_read_at' => $state->nextReadAt,
            'failures' => $state->failures,
            'failing_since' => $state->failingSince,
            'failure' => $state->failure?->value,
        ];
    }

    /**
     * @param list<mixed> $ids
     *
     * @return list<Uuid>
     */
    private static function images(array $ids): array
    {
        return array_filter($ids, is_string(...)) |> array_unique(...) |> array_values(...) |> (static fn (array $images): array => array_map(Uuid::fromString(...), $images));
    }

    /** @param array<string, string> $parameters */
    private function one(string $condition, array $parameters): ?PodcastFeed
    {
        $row = $this->connection->fetchAssociative("SELECT * FROM podcast_feeds WHERE {$condition}", $parameters);
        if ($row === false) {
            return null;
        }
        $time = static fn (string $column): ?DateTimeImmutable => $row[$column] === null ? null : new DateTimeImmutable($row[$column]);

        return PodcastFeed::reconstitute(new PodcastFeedState(
            showId: Uuid::fromString($row['show_id']),
            libraryId: Uuid::fromString($row['library_id']),
            address: FeedAddress::stored($row['address']),
            addedBy: $row['added_by'] === null ? null : Uuid::fromString($row['added_by']),
            createdAt: new DateTimeImmutable($row['created_at']),
            nextReadAt: $time('next_read_at'),
            readAt: $time('read_at'),
            etag: $row['etag'],
            modified: $row['modified'],
            picture: $row['picture'],
            failures: $row['failures'],
            failingSince: $time('failing_since'),
            failure: $row['failure'] === null ? null : FeedRefusal::from($row['failure']),
        ));
    }
}
