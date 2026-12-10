<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Activity\Application\Port\MovieLovePortInterface;
use App\Activity\Domain\Model\MediaActivity;
use App\Activity\Domain\Repository\MediaActivityRepositoryInterface;
use App\Auth\Domain\Model\User;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Domain\Model\Movie;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Tests\Functional\TestCase;

/**
 * Loving a movie stores Love on an activity row without recording a play. The play history
 * lists played activities only, so that row stays out of it while loved and after Love is removed.
 */
final class ActivityHistoryMovieLoveTest extends TestCase
{
    public function testAMovieLovedWithoutPlaybackStaysOutOfThePlayHistory(): void
    {
        $member = $this->createTestUser();
        $movie = $this->movie('Loved but never played');
        $love = $this->service(MovieLovePortInterface::class);
        $love->set($member->getId(), $movie->getId(), true);
        $played = MediaActivity::create($member->getId(), 'play');
        $played->recordPlay('web', 'browser');
        $this->service(MediaActivityRepositoryInterface::class)->save($played);
        $this->entityManager->clear();
        $expected = ['publicIds' => [$played->getPublicId()->toString()], 'total' => 1];

        self::assertSame([$movie->getId()->toString()], $love->lovedMovieIds($member->getId(), [$movie->getId()]));
        self::assertSame($expected, $this->history($member));

        $love->set($member->getId(), $movie->getId(), false);
        $this->entityManager->clear();
        self::assertSame($expected, $this->history($member));
    }

    /**
     * @return array{publicIds: list<string>, total: int}
     *
     * @phpstan-impure
     */
    private function history(User $member): array
    {
        $body = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/activity/history?limit=100', $member),
            200,
            'meta',
        );

        return ['publicIds' => array_column($body['data'], 'publicId'), 'total' => $body['meta']['total']];
    }

    private function movie(string $title): Movie
    {
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Library movies', 'movies-' . $suffix, '/media/movies-' . $suffix, 'movie', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();
        $movie = Movie::create($library->getId(), $title, 2026);
        $this->service(MoviePortInterface::class)->save($movie);

        return $movie;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = static::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
