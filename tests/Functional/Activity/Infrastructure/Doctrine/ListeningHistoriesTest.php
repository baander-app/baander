<?php

declare(strict_types=1);

namespace App\Tests\Functional\Activity\Infrastructure\Doctrine;

use App\Activity\Domain\Repository\MediaActivityRepositoryInterface;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Domain\Model\Movie;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;

/**
 * Collaborative filtering reads each member's song plays as song ID => play count. Movie
 * activities have no song ID, and a song row without a play carries no listening signal.
 */
final class ListeningHistoriesTest extends TestCase
{
    public function testHistoriesHoldOnlyPlayedSongs(): void
    {
        $album = $this->album($this->library('music'));
        $played = $this->song($album, 'Played');
        $unplayed = $this->song($album, 'Never played');
        $movie = $this->movie($this->library('movie'));
        $listener = $this->createTestUser()->getId();
        $viewer = $this->createTestUser()->getId();
        $this->activity($listener, 2, song: $played);
        $this->activity($listener, 0, song: $unplayed);
        $this->activity($listener, 1, movie: $movie);
        $this->activity($viewer, 4, movie: $movie);

        $activities = static::getContainer()->get(MediaActivityRepositoryInterface::class);
        self::assertInstanceOf(MediaActivityRepositoryInterface::class, $activities);
        $histories = $activities->getAllListeningHistories();

        self::assertSame([$played->toString() => 2], $histories[$listener->toString()] ?? null);
        self::assertArrayNotHasKey($viewer->toString(), $histories);
    }

    private function library(string $type): Uuid
    {
        $id = Uuid::v7();
        $suffix = random_bytes(4) |> bin2hex(...);
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO libraries (id, public_id, slug, name, path, type, sort_order, created_at, updated_at) VALUES (?, ?, ?, 'Library', ?, ?, 0, clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString(), $type . '-' . $suffix, '/media/' . $type . '-' . $suffix, $type],
        );

        return $id;
    }

    private function album(Uuid $library): Uuid
    {
        $id = Uuid::v7();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, 'Album', 'album', clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString(), $library->toString()],
        );

        return $id;
    }

    private function song(Uuid $album, string $title): Uuid
    {
        $id = Uuid::v7();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1000000, 'audio/flac', clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString(), $album->toString(), $title, '/music/' . $id->toString() . '.flac'],
        );

        return $id;
    }

    private function movie(Uuid $library): Uuid
    {
        $movie = Movie::create($library, 'Film', 2026);
        $movies = static::getContainer()->get(MoviePortInterface::class);
        self::assertInstanceOf(MoviePortInterface::class, $movies);
        $movies->save($movie);

        return $movie->getId();
    }

    /** Stores the member's activity; a positive count records plays, zero a row without one. */
    private function activity(Uuid $member, int $plays, ?Uuid $song = null, ?Uuid $movie = null): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, movie_id, play_count, last_played_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, clock_timestamp(), clock_timestamp())',
            [
                Uuid::v7()->toString(),
                (new PublicId())->toString(),
                $member->toString(),
                $plays > 0 ? 'play' : 'love',
                $song?->toString(),
                $movie?->toString(),
                $plays,
                $plays > 0 ? '2026-12-01 20:00:00+00' : null,
            ],
        );
    }
}
