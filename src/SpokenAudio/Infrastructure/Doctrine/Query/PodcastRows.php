<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\SpokenAudio\Application\Query\EpisodeSummary;
use App\SpokenAudio\Application\Query\ShowSummary;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use DateTimeImmutable;

/**
 * The SQL and the rows that the queries for administrators and for members share.
 *
 * @phpstan-type ShowRow array{
 *     id: string, public_id: string, library_public_id: string, title: string, author: ?string, cover_public_id: ?string,
 *     episodes: int, latest_on: ?string, latest_source: ?string, description?: ?string, feed_url?: ?string, ...
 * }
 * @phpstan-type EpisodeRow array{
 *     id: string, public_id: string, library_public_id: string, show_public_id: string, show_title: string, title: string,
 *     published_at: string, published_on: string, date_source: string, season: ?int, number: ?int, length_ms: int, condition: string, cover_public_id: ?string,
 *     description?: ?string, guid?: ?string, ...
 * }
 */
final readonly class PodcastRows
{
    /** Gives the row `known` when the file index knows the file of the row `episode` as one that is there. */
    public const string KNOWN = 'LEFT JOIN library_file_index known ON known.library_id = episode.library_id AND known.path = episode.path AND known.available';

    /** The row `episode` is in the lists of members: its file is there and plays, or the server can get it. A join instead of EXISTS, which would look up each file by itself. */
    public const string LISTED = "(episode.condition = 'awaited' OR (episode.condition = 'readable' AND known.id IS NOT NULL))";

    /** The row `episode` is in the lists of administrators, who also see the files that do not play. */
    public const string PRESENT = "(episode.condition = 'awaited' OR known.id IS NOT NULL)";

    /**
     * Whether nothing states the day of an episode of the row `show` that members see. Season and number then
     * order the whole show. It is asked with each list, because an episode can be gone after any scan.
     */
    public const string UNDATED = 'EXISTS (SELECT 1 FROM podcast_episodes undated'
        . ' JOIN library_file_index seen ON seen.library_id = undated.library_id AND seen.path = undated.path AND seen.available'
        . " WHERE undated.show_id = show.id AND undated.condition = 'readable'"
        . " AND undated.date_source IN ('" . DateSource::Year->value . "', '" . DateSource::File->value . "'))";

    /** Orders the row `episode` within its show, the oldest first, behind the day. A place in a season counts as the first when nothing names it. */
    public const array ORDER = ['COALESCE(episode.season, 0)', 'COALESCE(episode.number, 0)', 'episode.published_at', 'episode.sort_key COLLATE "C"', 'episode.id'];

    public const string SHOW_COLUMNS = 'show.id, show.public_id, library.public_id AS library_public_id, show.title, show.author, cover.public_id AS cover_public_id,'
        . ' held.episodes, held.latest_on, held.latest_source';

    /** For the columns above. With the parameter `playable`, false of which counts those that cannot be played too. */
    public const string SHOWS = <<<'SQL'
        FROM podcast_shows show
        JOIN libraries library ON library.id = show.library_id
        LEFT JOIN images cover ON cover.id = show.cover_image_id
        CROSS JOIN LATERAL (
            SELECT count(*) AS episodes, max(episode.published_on) AS latest_on,
                (array_agg(episode.date_source ORDER BY episode.published_on DESC, episode.published_at DESC, episode.id DESC))[1] AS latest_source
            FROM podcast_episodes episode
        SQL . ' ' . self::KNOWN . ' WHERE episode.show_id = show.id AND (' . self::LISTED . ' OR (NOT :playable AND ' . self::PRESENT . '))) held';

    public const string EPISODE_COLUMNS = <<<'SQL'
        episode.id, episode.public_id, library.public_id AS library_public_id, show.public_id AS show_public_id, show.title AS show_title, episode.title,
        episode.published_at, episode.published_on, episode.date_source, episode.season, episode.number, episode.length_ms, episode.condition, cover.public_id AS cover_public_id
        SQL;

    /** An episode without a picture shows that of its show. */
    public const string EPISODES = <<<'SQL'
        FROM podcast_episodes episode
        JOIN podcast_shows show ON show.id = episode.show_id
        JOIN libraries library ON library.id = episode.library_id
        LEFT JOIN images cover ON cover.id = COALESCE(episode.cover_image_id, show.cover_image_id)
        SQL;

    /** The position in the row `episode`, and the speed that the member chose for its show. */
    public const string LISTENING = <<<'SQL'
        LEFT JOIN listening_positions listening ON listening.podcast_episode_id = episode.id AND listening.user_id = :member
        LEFT JOIN podcast_show_choices choice ON choice.show_id = episode.show_id AND choice.user_id = :member
        SQL;

    public const string LISTENING_COLUMNS = 'NULL AS place_file, listening.offset_ms, listening.time_ms, listening.observed_at, listening.finished_at, choice.speed';

    /** @param bool $undated the answer of {@see self::UNDATED} */
    public static function order(bool $oldestFirst, bool $undated): string
    {
        $keys = [...($undated ? [] : ['episode.published_on']), ...self::ORDER];

        return implode($oldestFirst ? ', ' : ' DESC, ', $keys) . ($oldestFirst ? '' : ' DESC');
    }

    /** @param ShowRow $row */
    public static function show(array $row): ShowSummary
    {
        return new ShowSummary(
            publicId: $row['public_id'],
            libraryPublicId: $row['library_public_id'],
            facts: new ShowFacts($row['title'], $row['author'], $row['description'] ?? null, $row['feed_url'] ?? null),
            episodeCount: $row['episodes'],
            latest: $row['latest_on'] === null || $row['latest_source'] === null
                ? null
                : EpisodeDate::stored(new DateTimeImmutable($row['latest_on']), $row['latest_on'], DateSource::from($row['latest_source'])),
            coverPublicId: $row['cover_public_id'],
        );
    }

    /** @param EpisodeRow $row */
    public static function episode(array $row): EpisodeSummary
    {
        return new EpisodeSummary(
            publicId: $row['public_id'],
            libraryPublicId: $row['library_public_id'],
            showPublicId: $row['show_public_id'],
            showTitle: $row['show_title'],
            facts: new EpisodeFacts(
                title: $row['title'],
                date: EpisodeDate::stored(new DateTimeImmutable($row['published_at']), $row['published_on'], DateSource::from($row['date_source'])),
                season: $row['season'],
                number: $row['number'],
                description: $row['description'] ?? null,
                guid: $row['guid'] ?? null,
            ),
            length: $row['length_ms'] === 0 ? null : $row['length_ms'],
            hasFile: $row['condition'] !== AudioCondition::Awaited->value,
            coverPublicId: $row['cover_public_id'],
        );
    }
}
