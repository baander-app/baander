<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Port\EpisodeTimelinesInterface;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookChapters;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\PlayedFile;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL cannot join tables without an association on more than an ID.
 *
 * @phpstan-type EpisodeFileRow array{
 *     id: string, public_id: string, library_id: string, path: string, hash: string, length_ms: int, codec: ?string, stream_index: ?int, channels: ?int,
 *     title: string, show_title: string, cover: ?string,
 * }
 */
#[AsAlias(EpisodeTimelinesInterface::class)]
final readonly class EpisodeTimelineQuery implements EpisodeTimelinesInterface
{
    private const string FILE = 'FROM podcast_episodes episode ' . PodcastRows::KNOWN;

    public function __construct(
        private Connection $connection,
        private PodcastRepositoryInterface $podcasts,
        private BookChapters $chapters,
    ) {}

    #[\Override]
    public function of(Uuid $episode): ?BookTimeline
    {
        $row = $this->connection->fetchAssociative(
            'SELECT episode.public_id, episode.length_ms ' . self::FILE . ' WHERE episode.id = :episode AND ' . PodcastRows::LISTED,
            ['episode' => $episode->toString()],
        );

        return $row === false ? null : new BookTimeline([$row['public_id'] => $row['length_ms']]);
    }

    /** @return EpisodeFileRow|null the file of an episode that is there and plays, with what a player shows */
    public function file(PublicId $episode): ?array
    {
        /** @var EpisodeFileRow|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT episode.id, episode.public_id, episode.library_id, episode.path, episode.hash, episode.length_ms, episode.codec, episode.stream_index, episode.channels,'
            . ' episode.title, show.title AS show_title, cover.public_id AS cover ' . self::FILE
            . ' JOIN podcast_shows show ON show.id = episode.show_id LEFT JOIN images cover ON cover.id = COALESCE(episode.cover_image_id, show.cover_image_id)'
            . " WHERE episode.public_id = :episode AND episode.condition = 'readable' AND known.id IS NOT NULL",
            ['episode' => $episode->toString()],
        );

        return $row === false ? null : $row;
    }

    /** @return list<Chapter> as a book of one file has them */
    public function chapters(string $episode, int $length): array
    {
        return $this->chapters->of([new PlayedFile($length, null, '', Uuid::fromString($episode) |> $this->podcasts->findChapters(...))]);
    }
}
