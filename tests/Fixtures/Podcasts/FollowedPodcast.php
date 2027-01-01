<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Podcasts;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Message\ReadPodcastFeedMessage;
use App\Tests\Fixtures\Shared\JobKernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/** A committed podcast without episodes whose feed is due, in a library that the server keeps, for tests with several database sessions. */
final readonly class FollowedPodcast
{
    public const string FEED = 'https://media.baander.app/havnesnak.xml';

    private function __construct(private Connection $connection, public Uuid $library, public PublicId $libraryId, public string $show, public PublicId $showId)
    {
    }

    public static function insert(Connection $connection): self
    {
        $podcast = new self($connection, Uuid::v7(), new PublicId(), Uuid::v7()->toString(), new PublicId());
        $slug = 'podcasts-' . bin2hex(random_bytes(6));
        $connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, sort_order, kept, created_at, updated_at) VALUES (?, ?, 'Podcasts', ?, ?, 'podcast', 0, TRUE, now(), now())",
            [$podcast->library->toString(), $podcast->libraryId->toString(), $slug, "/storage/{$slug}"],
        );
        $connection->executeStatement(
            "INSERT INTO podcast_shows (id, public_id, library_id, title, described, locked_fields, search_key, created_at, updated_at) VALUES (?, ?, ?, 'Havnesnak', '[]', '[]', 'havnesnak', now(), now())",
            [$podcast->show, $podcast->showId->toString(), $podcast->library->toString()],
        );
        $connection->executeStatement(
            "INSERT INTO podcast_feeds (show_id, library_id, address, address_digest, next_read_at, created_at) VALUES (?, ?, ?, ?, now() - interval '1 minute', now())",
            [$podcast->show, $podcast->library->toString(), self::FEED, hash('sha256', self::FEED)],
        );

        return $podcast;
    }

    /** @return array<string, array{string, int}> so many episodes of December for the feed, one for each of its days and again from the first */
    public static function episodes(int $count): array
    {
        $episodes = [];
        for ($number = 1; $number <= $count; ++$number) {
            $episodes["nr-{$number}"] = ["Nr. {$number}", 1 + $number % 20];
        }

        return $episodes;
    }

    /** Reads the feed as the worker of the queue does. */
    public function read(JobKernel $worker): void
    {
        $worker->service(MessageBusInterface::class)->dispatch(new ReadPodcastFeedMessage($this->show), [new ReceivedStamp('async')]);
    }

    /** As if the hours to the next reading had gone by. */
    public function becomesDue(): void
    {
        $this->connection->executeStatement("UPDATE podcast_feeds SET next_read_at = now() - interval '1 minute' WHERE show_id = ?", [$this->show]);
    }

    public function count(): int
    {
        return $this->connection->fetchOne('SELECT count(*) FROM podcast_episodes WHERE show_id = ?', [$this->show]);
    }

    public function delete(): void
    {
        $this->connection->executeStatement('DELETE FROM libraries WHERE id = ?', [$this->library->toString()]);
    }
}
