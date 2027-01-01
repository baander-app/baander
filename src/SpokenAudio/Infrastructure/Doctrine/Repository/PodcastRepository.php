<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Repository;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Model\PodcastEpisodeState;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Model\PodcastShowState;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Domain\ValueObject\ShowField;
use App\SpokenAudio\Domain\ValueObject\ShowSurvey;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\PodcastChapterEntity;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\PodcastEpisodeEntity;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\PodcastShowEntity;
use App\SpokenAudio\Infrastructure\Doctrine\LibraryLock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Rows are inserted through the unit of work and detached; every update is one DQL statement on its ID. */
#[AsAlias(PodcastRepositoryInterface::class)]
final readonly class PodcastRepository implements PodcastRepositoryInterface
{
    private const string PRESENT = 'JOIN library_file_index known ON known.library_id = episode.library_id AND known.path = episode.path AND known.available';

    public function __construct(private EntityManagerInterface $entityManager) {}

    #[\Override]
    public function lockLibrary(Uuid $libraryId): void
    {
        LibraryLock::hold($this->entityManager->getConnection(), $libraryId);
    }

    #[\Override]
    public function lockShow(Uuid $libraryId, Uuid $showId): void
    {
        $connection = $this->entityManager->getConnection();
        // SQL because DQL has neither FOR KEY SHARE nor FOR NO KEY UPDATE. An import moves episodes between the shows of
        // its library and locks none of them. A library that the server keeps has no imports, and in it a subscription,
        // for which a member waits, goes on beside this.
        if ($connection->fetchOne('SELECT kept FROM libraries WHERE id = :library FOR KEY SHARE', ['library' => $libraryId->toString()]) !== true) {
            LibraryLock::share($connection, $libraryId);
        }
        $connection->executeQuery('SELECT 1 FROM podcast_shows WHERE id = :show FOR NO KEY UPDATE', ['show' => $showId->toString()])->free();
    }

    #[\Override]
    public function findShow(Uuid $id): ?PodcastShow
    {
        return $this->shows('s.id = :id', ['id' => $id->toString()])[0] ?? null;
    }

    #[\Override]
    public function findShowByPublicId(PublicId $publicId): ?PodcastShow
    {
        return $this->shows('s.publicId = :id', ['id' => $publicId->toString()])[0] ?? null;
    }

    #[\Override]
    public function findShowInFolder(Uuid $libraryId, string $folder): ?PodcastShow
    {
        return $this->shows('s.libraryId = :library AND s.folder = :folder', ['library' => $libraryId->toString(), 'folder' => $folder])[0] ?? null;
    }

    #[\Override]
    public function findPathsInPlace(string $showId): array
    {
        // SQL because DQL cannot join tables without an association on more than an ID.
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT episode.path FROM podcast_shows show JOIN podcast_episodes episode ON episode.show_id = show.id ' . self::PRESENT
            . " AND known.hash = episode.hash WHERE show.id = :show AND (show.folder = '' OR starts_with(episode.relative_path, show.folder || '/')) ORDER BY episode.id",
            ['show' => $showId],
        );
    }

    #[\Override]
    public function findShowsBelow(Uuid $libraryId, string $path): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            <<<'SQL'
                SELECT DISTINCT episode.show_id
                FROM library_file_index known
                JOIN podcast_episodes episode ON episode.library_id = known.library_id AND episode.hash = known.hash
                WHERE known.library_id = :library AND known.available AND starts_with(known.path, :folder)
                SQL,
            ['library' => $libraryId->toString(), 'folder' => "{$path}/"],
        );
    }

    #[\Override]
    public function findDirectories(array $showIds, string $root): array
    {
        return $showIds === [] ? [] : $this->entityManager->getConnection()->fetchAllNumeric(
            <<<'SQL'
                SELECT episode.show_id, regexp_replace(substr(known.path, length(CAST(:root AS text)) + 1), '/[^/]*$', ''), count(DISTINCT episode.id)
                FROM podcast_episodes episode
                JOIN library_file_index known ON known.library_id = episode.library_id AND known.hash = episode.hash AND known.available
                WHERE episode.show_id IN (:shows)
                GROUP BY 1, 2
                SQL,
            ['shows' => $showIds, 'root' => $root],
            ['shows' => ArrayParameterType::STRING],
        ) |> (static fn (array $rows): array => array_map(static fn (array $row): array => [$row[0], ltrim($row[1], '/'), $row[2]], $rows));
    }

    #[\Override]
    public function survey(Uuid $showId): ShowSurvey
    {
        // SQL because DQL cannot read the fields of a JSON column.
        $most = static fn (string $value): string => <<<SQL
            (SELECT jsonb_build_array({$value}, count(*)) FROM present WHERE {$value} IS NOT NULL GROUP BY {$value} ORDER BY count(*) DESC, {$value} LIMIT 1) AS {$value}
            SQL;
        $row = (array) $this->entityManager->getConnection()->fetchAssociative(
            'WITH present AS (SELECT '
            . "episode.tags -> 'album' AS album, COALESCE(episode.tags -> 'albumArtists', episode.tags -> 'artists') AS author, episode.tags -> 'feedUrl' AS feed_url,"
            . ' episode.cover_hash FROM podcast_episodes episode ' . self::PRESENT . " WHERE episode.show_id = :show AND episode.condition = 'readable') "
            . 'SELECT (SELECT count(*) FROM present) AS episodes, '
            . implode(', ', array_map($most, ['album', 'author', 'feed_url', 'cover_hash'])),
            ['show' => $showId->toString()],
        );
        $value = /** @return array{mixed, int}|null */ static fn (string $column): ?array => $row[$column] === null
            ? null
            : json_decode((string) $row[$column], true, flags: JSON_THROW_ON_ERROR);
        $author = $value('author');

        return new ShowSurvey(
            episodes: (int) $row['episodes'],
            album: $value('album'),
            author: $author === null ? null : [implode(', ', $author[0]), $author[1]],
            feedUrl: $value('feed_url'),
            coverHash: $value('cover_hash')[0] ?? null,
        );
    }

    #[\Override]
    public function findEmptyShows(array $ids): array
    {
        return $ids === [] ? [] : $this->entityManager
            ->createQuery(
                'SELECT s.id FROM ' . PodcastShowEntity::class . ' s WHERE s.id IN (:shows)'
                . ' AND NOT EXISTS (SELECT e.id FROM ' . PodcastEpisodeEntity::class . ' e WHERE e.showId = s.id) ORDER BY s.id',
            )
            ->setParameter('shows', $ids)
            ->getSingleColumnResult() |> (static fn (array $found): array => array_map(strval(...), $found));
    }

    #[\Override]
    public function findEpisode(Uuid $id): ?PodcastEpisode
    {
        return $this->episodes('e.id = :id', ['id' => $id->toString()])[0] ?? null;
    }

    #[\Override]
    public function findEpisodeByPublicId(PublicId $publicId): ?PodcastEpisode
    {
        return $this->episodes('e.publicId = :id', ['id' => $publicId->toString()])[0] ?? null;
    }

    #[\Override]
    public function findFilesLike(Uuid $libraryId, array $paths, array $hashes = [], array $audioHashes = []): array
    {
        $given = array_filter(['path' => $paths, 'hash' => $hashes, 'audioHash' => $audioHashes]);
        if ($given === []) {
            return [];
        }
        $conditions = array_map(static fn (string $field): string => "e.{$field} IN (:{$field})", array_keys($given));

        return $this->episodes('e.libraryId = :library AND (' . implode(' OR ', $conditions) . ')', ['library' => $libraryId->toString(), ...$given]);
    }

    #[\Override]
    public function findEpisodesNamed(Uuid $showId, array $names): array
    {
        // SQL because DQL has no regular expressions.
        $ids = $names === [] ? [] : $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM podcast_episodes WHERE show_id = :show AND path IS NOT NULL AND regexp_replace(relative_path, '\\.[^./]*$', '') IN (:names)",
            ['show' => $showId->toString(), 'names' => $names],
            ['names' => ArrayParameterType::STRING],
        );

        return $ids === [] ? [] : $this->episodes('e.id IN (:ids)', ['ids' => $ids]);
    }

    #[\Override]
    public function findChapters(Uuid $episodeId): array
    {
        $rows = $this->entityManager
            ->createQuery('SELECT c.title, c.startMs, c.endMs FROM ' . PodcastChapterEntity::class . ' c WHERE c.episodeId = :episode ORDER BY c.position')
            ->setParameter('episode', $episodeId->toString())
            ->getArrayResult();

        return array_map(static fn (array $row): Chapter => new Chapter($row['title'], (int) $row['startMs'], (int) $row['endMs']), array_values($rows));
    }

    #[\Override]
    public function addShow(PodcastShow $show): void
    {
        $this->insert(new PodcastShowEntity($show->getState()));
    }

    #[\Override]
    public function saveShow(PodcastShow $show): void
    {
        $state = $show->getState();
        $this->entityManager->createQuery(
            'UPDATE ' . PodcastShowEntity::class . ' s SET s.folder = :folder, s.title = :title, s.author = :author, s.description = :description, s.feedUrl = :feed,'
            . ' s.described = :described, s.lockedFields = :locked, s.coverImageId = :cover, s.coverHash = :coverHash,'
            . ' s.searchKey = :searchKey, s.updatedAt = :updated WHERE s.id = :id',
        )
            ->setParameter('folder', $state->folder)
            ->setParameter('title', $state->facts->title)
            ->setParameter('author', $state->facts->author)
            ->setParameter('description', $state->facts->description)
            ->setParameter('feed', $state->facts->feedUrl)
            ->setParameter('described', $state->described->toArray(), Types::JSON)
            ->setParameter('locked', array_column($state->lockedFields, 'value'), Types::JSON)
            ->setParameter('cover', $state->coverImageId?->toString())
            ->setParameter('coverHash', $state->coverHash)
            ->setParameter('searchKey', PodcastShowEntity::searchKey($state->facts))
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    /** One after the other, because members' choices go with a show and an account deletion locks those in the order of the shows. */
    #[\Override]
    public function removeShows(array $ids): void
    {
        sort($ids);
        foreach ($ids as $id) {
            $this->entityManager->createQuery('DELETE FROM ' . PodcastShowEntity::class . ' s WHERE s.id = :id')->setParameter('id', $id)->execute();
        }
    }

    #[\Override]
    public function addEpisode(PodcastEpisode $episode): void
    {
        $this->insert(new PodcastEpisodeEntity($episode));
    }

    #[\Override]
    public function saveEpisode(PodcastEpisode $episode): void
    {
        $state = $episode->getState();
        $contents = $state->contents;
        $facts = $state->facts;
        $date = $episode->getDate();
        $this->entityManager->createQuery(
            'UPDATE ' . PodcastEpisodeEntity::class . ' e SET e.showId = :show, e.path = :path, e.relativePath = :relative, e.hash = :hash, e.audioHash = :audioHash,'
            . ' e.size = :size, e.condition = :condition, e.lengthMs = :length, e.codec = :codec, e.streamIndex = :stream, e.channels = :channels,'
            . ' e.embeddedCoverHash = :embedded, e.tags = :tags, e.title = :title, e.publishedAt = :publishedAt, e.publishedOn = :publishedOn, e.dateSource = :source,'
            . ' e.season = :season, e.number = :number, e.description = :description, e.guid = :guid, e.described = :described, e.lockedFields = :locked,'
            . ' e.coverImageId = :cover, e.coverHash = :coverHash, e.searchKey = :searchKey, e.sortKey = :sortKey, e.updatedAt = :updated WHERE e.id = :id',
        )
            ->setParameter('show', $state->showId->toString())
            ->setParameter('path', $state->path)
            ->setParameter('relative', $state->relativePath)
            ->setParameter('hash', $state->hash)
            ->setParameter('audioHash', $contents->audioHash)
            ->setParameter('size', $state->size, Types::BIGINT)
            ->setParameter('condition', $contents->condition->value)
            ->setParameter('length', $contents->length, Types::BIGINT)
            ->setParameter('codec', $contents->codec)
            ->setParameter('stream', $contents->streamIndex, Types::INTEGER)
            ->setParameter('channels', $contents->channels, Types::INTEGER)
            ->setParameter('embedded', $state->embeddedCoverHash)
            ->setParameter('tags', $contents->tags->toArray(), Types::JSON)
            ->setParameter('title', $facts->title)
            ->setParameter('publishedAt', $date->at, Types::DATETIME_IMMUTABLE)
            ->setParameter('publishedOn', $date->day)
            ->setParameter('source', $date->source->value)
            ->setParameter('season', $facts->season, Types::INTEGER)
            ->setParameter('number', $facts->number, Types::INTEGER)
            ->setParameter('description', $facts->description)
            ->setParameter('guid', $facts->guid)
            ->setParameter('described', $state->described->toArray(), Types::JSON)
            ->setParameter('locked', array_column($state->lockedFields, 'value'), Types::JSON)
            ->setParameter('cover', $state->coverImageId?->toString())
            ->setParameter('coverHash', $state->coverHash)
            ->setParameter('searchKey', PodcastEpisodeEntity::searchKey($facts))
            ->setParameter('sortKey', PodcastEpisodeEntity::sortKey($state->relativePath))
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    #[\Override]
    public function replaceChapters(PodcastEpisode $episode, array $chapters): void
    {
        $this->entityManager->createQuery('DELETE FROM ' . PodcastChapterEntity::class . ' c WHERE c.episodeId = :episode')
            ->setParameter('episode', $episode->getId()->toString())
            ->execute();
        ChapterRows::insert($this->entityManager->getConnection(), 'podcast_chapters', 'episode_id', $episode->getId(), $chapters);
    }

    #[\Override]
    public function copyChapters(array $sources): void
    {
        ChapterRows::copy($this->entityManager->getConnection(), 'podcast_chapters', 'episode_id', $sources);
    }

    private function insert(object $row): void
    {
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    /**
     * @param array<string, string|list<string>> $parameters
     *
     * @return list<PodcastShow>
     */
    private function shows(string $condition, array $parameters): array
    {
        $rows = $this->entityManager->createQuery('SELECT s FROM ' . PodcastShowEntity::class . ' s WHERE ' . $condition)
            ->setParameters($parameters)
            ->getArrayResult();

        return array_map(static fn (array $row): PodcastShow => PodcastShow::reconstitute(new PodcastShowState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            libraryId: $row['libraryId'],
            folder: $row['folder'],
            facts: new ShowFacts($row['title'], $row['author'], $row['description'], $row['feedUrl']),
            described: ShowFacts::fromArray($row['described']),
            lockedFields: array_map(ShowField::from(...), $row['lockedFields']),
            coverImageId: $row['coverImageId'],
            coverHash: $row['coverHash'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        )), array_values($rows));
    }

    /**
     * @param array<string, string|list<string>> $parameters
     *
     * @return list<PodcastEpisode>
     */
    private function episodes(string $condition, array $parameters): array
    {
        $rows = $this->entityManager
            ->createQuery('SELECT e FROM ' . PodcastEpisodeEntity::class . ' e WHERE ' . $condition . ' ORDER BY e.createdAt ASC, e.id ASC')
            ->setParameters($parameters)
            ->getArrayResult();

        return array_map(static fn (array $row): PodcastEpisode => PodcastEpisode::reconstitute(new PodcastEpisodeState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            showId: $row['showId'],
            libraryId: $row['libraryId'],
            path: $row['path'],
            relativePath: $row['relativePath'],
            hash: $row['hash'],
            size: (int) $row['size'],
            contents: new AudioFileContents(
                condition: AudioCondition::from($row['condition']),
                audioHash: $row['audioHash'],
                length: (int) $row['lengthMs'],
                codec: $row['codec'],
                streamIndex: $row['streamIndex'],
                channels: $row['channels'],
                hasCover: $row['embeddedCoverHash'] !== null,
                tags: AudioTags::fromArray($row['tags']),
            ),
            facts: new EpisodeFacts(
                title: $row['title'],
                date: EpisodeDate::stored($row['publishedAt'], $row['publishedOn']->format('Y-m-d'), DateSource::from($row['dateSource'])),
                season: $row['season'],
                number: $row['number'],
                description: $row['description'],
                guid: $row['guid'],
            ),
            described: EpisodeFacts::fromArray($row['described']),
            lockedFields: array_map(EpisodeField::from(...), $row['lockedFields']),
            coverImageId: $row['coverImageId'],
            coverHash: $row['coverHash'],
            embeddedCoverHash: $row['embeddedCoverHash'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        )), array_values($rows));
    }
}
