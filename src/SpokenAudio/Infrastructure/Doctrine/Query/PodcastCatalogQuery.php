<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\SpokenAudio\Application\Port\PodcastCatalogReadInterface;
use App\SpokenAudio\Application\Port\SubscriptionsInterface;
use App\SpokenAudio\Application\Query\EpisodeDetail;
use App\SpokenAudio\Application\Query\EpisodeReview;
use App\SpokenAudio\Application\Query\EpisodeReviewReason;
use App\SpokenAudio\Application\Query\ShowDetail;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;
use App\SpokenAudio\Domain\ValueObject\ShowField;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has neither LIKE ALL over a list nor lateral subqueries.
 *
 * @phpstan-import-type EpisodeRow from PodcastRows
 * @phpstan-import-type ShowRow from PodcastRows
 *
 * @phpstan-type EpisodeDetailRow EpisodeRow&array{relative_path: string, size: int, condition: string, available: bool, locked_fields: string}
 */
#[AsAlias(PodcastCatalogReadInterface::class)]
final readonly class PodcastCatalogQuery implements PodcastCatalogReadInterface
{
    private const string EPISODE = 'SELECT ' . PodcastRows::EPISODE_COLUMNS . ', episode.description, episode.guid, episode.relative_path, episode.size,'
        . ' episode.locked_fields, known.id IS NOT NULL AS available ' . PodcastRows::EPISODES . ' ' . PodcastRows::KNOWN;

    private const string REVIEWED = PodcastRows::KNOWN . " WHERE known.id IS NOT NULL AND (episode.condition <> 'readable' OR episode.date_source = 'file')";

    public function __construct(
        private Connection $connection,
        private SubscriptionsInterface $subscriptions,
    ) {}

    #[\Override]
    public function shows(SearchOptions $options, ?PublicId $library = null): SearchResult
    {
        [$named, $parameters] = AudiobookRows::named('show.search_key', $options->getQuery());
        $parameters += ['library' => $library?->toString(), 'playable' => false];
        $from = "FROM podcast_shows show JOIN libraries library ON library.id = show.library_id WHERE (CAST(:library AS text) IS NULL OR library.public_id = :library) AND {$named}"
            . ' AND EXISTS (SELECT 1 FROM podcast_episodes episode ' . PodcastRows::KNOWN . ' WHERE episode.show_id = show.id AND ' . PodcastRows::PRESENT . ')';
        /** @var list<ShowRow> $rows */
        $rows = $this->rows(
            'SELECT ' . PodcastRows::SHOW_COLUMNS . ' ' . PodcastRows::SHOWS
            . " WHERE show.id IN (SELECT show.id {$from} ORDER BY show.title, show.id LIMIT :limit OFFSET :offset) ORDER BY show.title, show.id",
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(array_map(PodcastRows::show(...), $rows), $this->rows("SELECT count(*) AS total {$from}", $parameters)[0]['total']);
    }

    #[\Override]
    public function show(PublicId $id): ?ShowDetail
    {
        /** @var (ShowRow&array{folder: ?string, locked_fields: string})|null $row */
        $row = $this->rows(
            'SELECT ' . PodcastRows::SHOW_COLUMNS . ', show.description, show.feed_url, show.folder, show.locked_fields '
            . PodcastRows::SHOWS . ' WHERE show.public_id = :id',
            ['id' => $id->toString(), 'playable' => false],
        )[0] ?? null;

        return $row === null ? null : new ShowDetail(
            PodcastRows::show($row),
            $row['folder'],
            array_map(ShowField::from(...), json_decode($row['locked_fields'], true, flags: JSON_THROW_ON_ERROR)),
            $this->subscriptions->ofShow($id),
        );
    }

    #[\Override]
    public function episodesOf(PublicId $show, SearchOptions $options): ?SearchResult
    {
        /** @var array{id: string, undated: bool}|null $row */
        $row = $this->rows('SELECT show.id, ' . PodcastRows::UNDATED . ' AS undated FROM podcast_shows show WHERE show.public_id = :show', ['show' => $show->toString()])[0] ?? null;
        if ($row === null) {
            return null;
        }
        [$named, $parameters] = AudiobookRows::named('episode.search_key', $options->getQuery());
        $parameters += ['show' => $row['id']];
        $where = "WHERE episode.show_id = :show AND {$named}";
        $rows = $this->rows(
            self::EPISODE . " {$where} ORDER BY " . PodcastRows::order(false, $row['undated']) . ' LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(array_map(self::detail(...), $rows), $this->rows("SELECT count(*) AS total FROM podcast_episodes episode {$where}", $parameters)[0]['total']);
    }

    #[\Override]
    public function episode(PublicId $id): ?EpisodeDetail
    {
        $row = $this->rows(self::EPISODE . ' WHERE episode.public_id = :id', ['id' => $id->toString()])[0] ?? null;

        return $row === null ? null : self::detail($row);
    }

    #[\Override]
    public function reviews(SearchOptions $options): SearchResult
    {
        $rows = $this->rows(
            self::EPISODE . ' WHERE episode.id IN (SELECT episode.id FROM podcast_episodes episode JOIN podcast_shows show ON show.id = episode.show_id ' . self::REVIEWED
            . ' ORDER BY show.title, show.id, episode.sort_key COLLATE "C", episode.id LIMIT :limit OFFSET :offset) ORDER BY show.title, show.id, episode.sort_key COLLATE "C", episode.id',
            ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(
            array_map(static function (array $row): EpisodeReview {
                $episode = self::detail($row);

                return new EpisodeReview($episode, match ($episode->condition) {
                    AudioCondition::Damaged => EpisodeReviewReason::Damaged,
                    AudioCondition::Unsupported => EpisodeReviewReason::Unsupported,
                    AudioCondition::Readable, AudioCondition::Awaited => EpisodeReviewReason::UncertainDate,
                });
            }, $rows),
            $this->rows('SELECT count(*) AS total FROM podcast_episodes episode ' . self::REVIEWED, [])[0]['total'],
        );
    }

    /** @param array<string, mixed> $row */
    private static function detail(array $row): EpisodeDetail
    {
        /** @var EpisodeDetailRow $row */
        return new EpisodeDetail(
            PodcastRows::episode($row),
            $row['relative_path'],
            $row['size'],
            AudioCondition::from($row['condition']),
            $row['available'],
            array_map(EpisodeField::from(...), json_decode($row['locked_fields'], true, flags: JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        return $this->connection->fetchAllAssociative($sql, $parameters, ['playable' => Types::BOOLEAN]);
    }
}
