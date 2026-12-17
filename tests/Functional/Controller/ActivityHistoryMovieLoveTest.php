<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Activity\Domain\Model\MediaActivity;
use App\Activity\Domain\Repository\MediaActivityRepositoryInterface;
use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Catalog\IndexedMovie;
use App\Tests\Functional\TestCase;

/**
 * A member's love of a movie is stored apart from play history. Loving a movie writes no play, so
 * a loved movie the member never played stays out of the play history; once played, its one play
 * row reports the love. The favorites list orders by the time of each love, which a play leaves
 * as it was.
 */
final class ActivityHistoryMovieLoveTest extends TestCase
{
    public function testLovingAMovieWritesNoPlayAndAnswersAsTheMovieApiDid(): void
    {
        $member = $this->createTestUser();
        $movie = $this->movie($member, 'Loved but never played');
        $played = MediaActivity::create($member->getId(), 'play');
        $played->recordPlay('web', 'browser');
        $this->service(MediaActivityRepositoryInterface::class)->save($played);
        $history = ['publicIds' => [$played->getPublicId()->toString()], 'total' => 1];

        foreach ([1, 2] as $attempt) {
            self::assertSame(['moviePublicId' => $movie, 'favorited' => true], $this->change('PUT', $member, $movie), "Set {$attempt}");
        }
        self::assertSame([$movie => true], $this->state($member, $movie));
        self::assertSame($history, $this->history($member));
        self::assertSame(0, $this->movieRows($member));

        foreach ([1, 2] as $attempt) {
            self::assertSame(['moviePublicId' => $movie, 'favorited' => false], $this->change('DELETE', $member, $movie), "Unset {$attempt}");
        }
        self::assertSame([$movie => false], $this->state($member, $movie));
        self::assertSame($history, $this->history($member));
        self::assertSame(0, $this->movieRows($member));
    }

    public function testAPlayedMovieHasOnePlayRowThatReportsTheLove(): void
    {
        $member = $this->createTestUser();
        $movie = $this->movie($member, 'Loved, then played');
        $this->change('PUT', $member, $movie);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $member, ['movieId' => $movie]), 201);

        [$row] = $this->rows($member);
        self::assertSame(['play', true, 1, $movie], [$row['activityType'], $row['love'], $row['playCount'], $row['movieId']]);

        $this->change('DELETE', $member, $movie);
        self::assertSame([[...$row, 'love' => false]], $this->rows($member));
    }

    public function testTheFavoritesListOrdersByTheTimeOfEachLoveAndAPlayLeavesTheOrder(): void
    {
        $member = $this->createTestUser();
        $first = $this->movie($member, 'Loved first');
        $second = $this->movie($member, 'Loved second');
        $this->change('PUT', $member, $first);
        $this->change('PUT', $member, $second);
        self::assertSame([$second, $first], $this->favorites($member));

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $member, ['movieId' => $first]), 201);

        self::assertSame([$second, $first], $this->favorites($member));
    }

    /** @return array<string, mixed> the answer's data */
    private function change(string $method, User $member, string $movie): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest($method, '/api/user/movies/loved/' . $movie, $member), 200, 'data')['data'];
    }

    /** @return array<string, bool> */
    private function state(User $member, string $movie): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/movies/loved/state?movieIds=' . $movie, $member), 200, 'data')['data'];
    }

    /**
     * @return list<string> the public IDs of the member's favorite movies, in the list's order
     *
     * @phpstan-impure
     */
    private function favorites(User $member): array
    {
        return array_column($this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/movies/loved', $member), 200, 'data')['data'], 'publicId');
    }

    /**
     * @return array{publicIds: list<string>, total: int}
     *
     * @phpstan-impure
     */
    private function history(User $member): array
    {
        $body = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/activity/history?limit=100', $member), 200, 'meta');

        return ['publicIds' => array_column($body['data'], 'publicId'), 'total' => $body['meta']['total']];
    }

    /** @return list<array<string, mixed>> the member's play history rows */
    private function rows(User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/activity/history?limit=100', $member), 200, 'data')['data'];
    }

    private function movieRows(User $member): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM media_activities WHERE user_id = ? AND movie_id IS NOT NULL',
            [$member->getId()->toString()],
        );
    }

    /** A movie with an available video in a library the member can read; returns its public ID. */
    private function movie(User $member, string $title): string
    {
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Movies', 'movies-' . $suffix, '/media/movies-' . $suffix, 'movie', 'local');
        $movie = new MovieEntity(new PublicId(), $library, $title);
        $this->entityManager->persist($library);
        $this->entityManager->persist($movie);
        $this->entityManager->flush();
        IndexedMovie::add($this->entityManager, $movie);
        $this->entityManager->flush();
        $this->service(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());

        return $movie->getPublicId()->toString();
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
