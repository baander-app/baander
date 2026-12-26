<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\CommandHandler\RecordPlayHandler;
use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Activity\Infrastructure\Doctrine\MovieActivityWrite;
use App\Activity\Infrastructure\Doctrine\Query\MovieHistoryReadQuery;
use App\Activity\Infrastructure\Doctrine\Repository\MediaActivityRepository;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Infrastructure\Doctrine\Repository\MovieRepository;
use App\Catalog\Infrastructure\MemberMovieHistory;
use App\Catalog\Infrastructure\MemberLove;
use App\Catalog\Infrastructure\MovieService;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A member's movie favorites and movie history on PostgreSQL. A favorite is a love of the movie,
 * stored apart from play history: loving a movie writes no play, and a play changes no love. A
 * set locks the movie's row before it stores the love, so a deletion of the movie that holds the
 * row first makes the set answer not found.
 */
final class MemberMovieFeaturesPersistenceTest extends TestCase
{
    private Connection $connection;
    private string $schema;
    private Uuid $member;
    private Uuid $other;
    private MockClock $clock;
    /** @var array<string,Movie> */
    private array $movies = [];
    /** @var array<string,bool> */
    private array $visible = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->schema = 'member_movies_' . bin2hex(random_bytes(8));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach (['users', 'movies', 'media_activities', 'movie_loves'] as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->connection, $table);
        }
        $this->connection->executeStatement('ALTER TABLE movie_loves ADD CONSTRAINT fk_movie_loves_movie_id FOREIGN KEY (movie_id) REFERENCES movies (id) ON DELETE CASCADE');
        $this->connection->executeStatement('ALTER TABLE movie_loves ADD CONSTRAINT fk_movie_loves_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->clock = new MockClock(new \DateTimeImmutable('2026-12-01 18:00:00.000001+00:00'));
        $this->member = Uuid::v7();
        $this->other = Uuid::v7();
        foreach ([$this->member, $this->other] as $member) {
            $this->connection->insert('users', [
                'id' => $member->toString(),
                'public_id' => new PublicId()->toString(),
                'name' => 'Movie member',
                'email' => $member->toString() . '@baander.app',
                'password' => 'fixture',
                'created_at' => '2026-11-30T12:00:00+00:00',
                'updated_at' => '2026-11-30T12:00:00+00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testALoveIsIdempotentOwnedByItsMemberAndWritesNoPlay(): void
    {
        $movie = $this->movie('Friday movie');
        $favorites = $this->favorites();
        $scope = LibraryReadScope::unrestricted();

        $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), true);
        $this->clock->modify('+1 hour');
        $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), true);
        self::assertSame([[$movie->getId()->toString(), $this->member->toString(), '2026-12-01 18:00:00.000001+00']], $this->loves());
        self::assertSame([$movie->getPublicId()->toString() => true], $favorites->state($this->member, LoveKind::Movie, $scope, [$movie->getPublicId()]));
        self::assertSame([$movie->getPublicId()->toString() => false], $favorites->state($this->other, LoveKind::Movie, $scope, [$movie->getPublicId()]));
        self::assertSame(0, $favorites->loved($this->other, LoveKind::Movie, $scope, SearchOptions::create(''))->getTotal());

        $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), false);
        self::assertSame([], $this->loves());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_activities'));
    }

    public function testALoveBeforeTheFirstPlayLeavesHistoryToThePlayAndAnUnsetLeavesThePlay(): void
    {
        $movie = $this->movie('Loved before playing');
        $favorites = $this->favorites();
        $scope = LibraryReadScope::unrestricted();
        $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), true);
        $history = new MemberMovieHistory(new MovieHistoryReadQuery($this->connection), $this->discovery());
        self::assertSame(0, $history->recent($this->member, $scope, SearchOptions::create(''))->getTotal());

        $manager = ArtistImportIdentityRace::entityManager($this->connection);
        $repository = new MediaActivityRepository($manager);
        $transaction = $this->transaction($this->connection);
        $played = new RecordPlayHandler($repository, $repository, new MovieActivityWrite($manager, $transaction), $transaction)(
            new RecordPlayCommand($this->member, movieId: $movie->getId(), platform: 'web', player: 'browser'),
        );
        self::assertSame(['play', 1], [$played->getActivityType(), $played->getPlayCount()]);
        self::assertSame(1, $history->recent($this->member, $scope, SearchOptions::create(''))->getTotal());

        $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), false);
        $reloaded = $repository->findByUuid($played->getId());
        self::assertNotNull($reloaded);
        self::assertSame(1, $reloaded->getPlayCount());
        self::assertNotNull($reloaded->getLastPlayedAt());
        self::assertSame([$movie->getPublicId()->toString() => false], $favorites->state($this->member, LoveKind::Movie, $scope, [$movie->getPublicId()]));
    }

    public function testFavoritesFollowTheTimeOfEachLoveAndLoveLeavesPlayMetadataAsItWas(): void
    {
        $played = $this->movie('Played seven times');
        $other = $this->movie('Never played');
        $this->activity($this->member, $played, '2026-11-01T18:00:00+00:00', plays: 7);
        $scope = LibraryReadScope::unrestricted();
        $favorites = $this->favorites();
        $favorites->set($this->member, LoveKind::Movie, $scope, $played->getPublicId(), true);
        $this->clock->modify('+1 second');
        $favorites->set($this->member, LoveKind::Movie, $scope, $other->getPublicId(), true);

        self::assertSame([$other, $played], array_column($favorites->loved($this->member, LoveKind::Movie, $scope, SearchOptions::create(''))->getItems(), 'movie'));
        $favorites->set($this->member, LoveKind::Movie, $scope, $played->getPublicId(), false);
        self::assertSame(
            [7, '2026-11-01 18:00:00+00'],
            $this->connection->fetchNumeric('SELECT play_count, last_played_at FROM media_activities WHERE movie_id = ?', [$played->getId()->toString()]),
        );
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_activities'));
    }

    public function testUnavailableFavoriteDoesNotConsumeAPageOrExposeState(): void
    {
        $hidden = $this->movie('Unavailable movie');
        $visible = $this->movie('Available movie');
        $favorites = $this->favorites();
        $scope = LibraryReadScope::unrestricted();
        foreach ([$hidden, $visible] as $movie) {
            $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), true);
        }
        $this->visible[$hidden->getPublicId()->toString()] = false;

        $result = $favorites->loved($this->member, LoveKind::Movie, $scope, SearchOptions::create('', 1));
        self::assertSame(1, $result->getTotal());
        self::assertSame($visible, $result->getItems()[0]['movie']);
        self::assertSame(
            [$visible->getPublicId()->toString() => true],
            $favorites->state($this->member, LoveKind::Movie, $scope, [$hidden->getPublicId(), $visible->getPublicId()]),
        );
        $this->expectException(NotFoundException::class);
        $favorites->set($this->other, LoveKind::Movie, $scope, $hidden->getPublicId(), true);
    }

    public function testRemovingAFavoriteCanBeRetried(): void
    {
        $movie = $this->movie('One movie');
        $favorites = $this->favorites();
        $scope = LibraryReadScope::unrestricted();
        $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), true);
        $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), false);
        $favorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), false);

        self::assertSame(0, $favorites->loved($this->member, LoveKind::Movie, $scope, SearchOptions::create(''))->getTotal());
    }

    public function testASetWaitsForAnUncommittedLoveOfTheSameMovieAndKeepsOneLove(): void
    {
        $movie = $this->movie('Concurrent favorite');
        $scope = LibraryReadScope::unrestricted();
        $otherConnection = ArtistImportIdentityRace::connect($this->schema);
        $otherConnection->executeStatement("SET lock_timeout TO '50ms'");
        $otherFavorites = $this->favorites($otherConnection);
        $this->connection->beginTransaction();
        try {
            $this->favorites()->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), true);
            try {
                $otherFavorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), true);
                self::fail('The second set must wait for the first set\'s transaction.');
            } catch (DriverException $error) {
                self::assertSame('55P03', $error->getSQLState());
                self::assertSame(0, (int) $otherConnection->fetchOne('SELECT COUNT(*) FROM movie_loves'));
            }
            $this->connection->commit();
            $otherFavorites->set($this->member, LoveKind::Movie, $scope, $movie->getPublicId(), true);
            self::assertSame(1, (int) $otherConnection->fetchOne('SELECT COUNT(*) FROM movie_loves'));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $otherConnection->close();
        }
    }

    /**
     * A deletion locks the movie's row FOR UPDATE before it deletes it. A set waits for that lock
     * before it stores anything, rather than storing a love whose check of the movie then waits.
     */
    public function testASetWaitsAtTheMoviesRowWhileADeletionHoldsIt(): void
    {
        $movie = $this->movie('Being deleted');
        $other = ArtistImportIdentityRace::connect($this->schema);
        $other->executeStatement("SET lock_timeout TO '50ms'");
        $this->connection->beginTransaction();
        try {
            $this->connection->executeQuery('SELECT id FROM movies WHERE id = ? FOR UPDATE', [$movie->getId()->toString()])->free();
            try {
                $this->favorites($other)->set($this->member, LoveKind::Movie, LibraryReadScope::unrestricted(), $movie->getPublicId(), true);
                self::fail('The set must wait for the transaction that holds the movie.');
            } catch (DriverException $error) {
                self::assertSame('55P03', $error->getSQLState());
                self::assertStringContainsString('FROM movies', (string) $error->getQuery()?->getSQL());
            }
        } finally {
            $this->connection->rollBack();
            $other->close();
        }
    }

    public function testASetOfAMovieDeletedAfterItWasFoundAnswersNotFound(): void
    {
        $movie = $this->movie('Deleted meanwhile');
        $this->connection->delete('movies', ['id' => $movie->getId()->toString()]);

        try {
            $this->favorites()->set($this->member, LoveKind::Movie, LibraryReadScope::unrestricted(), $movie->getPublicId(), true);
            self::fail('A set of a movie that no longer exists must answer not found.');
        } catch (NotFoundException) {
            self::assertSame([], $this->loves());
        }
    }

    public function testASetForAMemberWhoseAccountIsGoneReportsTheMemberGone(): void
    {
        $movie = $this->movie('Loved by a deleted account');
        $this->connection->delete('users', ['id' => $this->member->toString()]);

        $this->expectException(MemberGoneException::class);
        $this->favorites()->set($this->member, LoveKind::Movie, LibraryReadScope::unrestricted(), $movie->getPublicId(), true);
    }

    public function testMovieHistorySurvivesMoreThanOneHundredNewerMusicActivities(): void
    {
        $movie = $this->movie('Earlier movie');
        $this->activity($this->member, $movie, '2026-10-03T18:00:00+00:00');
        for ($index = 0; $index < 105; ++$index) {
            $this->activity($this->member, null, '2026-11-01T18:00:00+00:00');
        }
        $this->activity($this->other, $this->movie('Other member movie'), '2026-11-02T18:00:00+00:00');
        $history = new MemberMovieHistory(new MovieHistoryReadQuery($this->connection), $this->discovery());

        $result = $history->recent($this->member, LibraryReadScope::unrestricted(), SearchOptions::create('', 1));

        self::assertSame(1, $result->getTotal());
        self::assertSame($movie, $result->getItems()[0]['movie']);
    }

    public function testHistoryDeduplicatesTitlesAndSkipsUnavailableBeforePaging(): void
    {
        $hidden = $this->movie('Hidden movie');
        $first = $this->movie('First visible');
        $second = $this->movie('Second visible');
        $this->activity($this->member, $hidden, '2026-11-05T18:00:00+00:00');
        $this->activity($this->member, $first, '2026-11-04T18:00:00+00:00');
        $this->activity($this->member, $first, '2026-11-03T18:00:00+00:00');
        $this->activity($this->member, $second, '2026-11-02T18:00:00+00:00');
        $this->visible[$hidden->getPublicId()->toString()] = false;
        $history = new MemberMovieHistory(new MovieHistoryReadQuery($this->connection), $this->discovery());

        $result = $history->recent($this->member, LibraryReadScope::unrestricted(), SearchOptions::create('', 1, 1));

        self::assertSame(2, $result->getTotal());
        self::assertSame($second, $result->getItems()[0]['movie']);
    }

    private function favorites(?Connection $connection = null): MemberLove
    {
        $connection ??= $this->connection;
        $manager = ArtistImportIdentityRace::entityManager($connection);

        return new MemberLove(
            new LoveStore($manager, $this->clock),
            $this->createStub(SongPortInterface::class),
            $this->createStub(AlbumPortInterface::class),
            $this->createStub(ArtistPortInterface::class),
            new MovieService(new MovieRepository($manager)),
            $this->discovery(),
            $this->transaction($connection),
        );
    }

    private function transaction(Connection $connection): TransactionPortInterface
    {
        return new class ($connection) implements TransactionPortInterface {
            public function __construct(private Connection $connection)
            {
            }

            public function run(callable $operation): mixed
            {
                return $this->connection->transactional(static fn (): mixed => $operation());
            }
        };
    }

    private function discovery(): MovieDiscoveryReadInterface
    {
        $rows = function (array $keys): array {
            $rows = [];
            foreach ($keys as $key) {
                if (!($this->visible[$key] ?? false)) {
                    continue;
                }
                $rows[] = [
                    'movie' => $this->movies[$key],
                    'watched' => false,
                    'progress' => null,
                    'defaultVideoPublicId' => null,
                    'videos' => [],
                    'extras' => [],
                    'libraryPublicId' => (new PublicId())->toString(),
                    'metadataSource' => null,
                ];
            }

            return $rows;
        };
        $discovery = $this->createStub(MovieDiscoveryReadInterface::class);
        $discovery->method('moviesByPublicIds')->willReturnCallback(
            static fn (array $ids): array => $rows(array_map(static fn (PublicId $id): string => $id->toString(), $ids)),
        );
        $discovery->method('moviesByIds')->willReturnCallback(function (array $ids) use ($rows): array {
            $publicIds = [];
            foreach ($this->movies as $publicId => $movie) {
                $publicIds[$movie->getId()->toString()] = $publicId;
            }

            return $rows(array_map(static fn (Uuid $id): string => $publicIds[$id->toString()], $ids));
        });

        return $discovery;
    }

    /** @return list<list<mixed>> each love's movie, member and time, oldest first */
    private function loves(): array
    {
        return $this->connection->fetchAllNumeric('SELECT movie_id, user_id, loved_at FROM movie_loves ORDER BY loved_at');
    }

    private function movie(string $title): Movie
    {
        $movie = Movie::create(Uuid::v7(), $title);
        $this->movies[$movie->getPublicId()->toString()] = $movie;
        $this->visible[$movie->getPublicId()->toString()] = true;
        $this->connection->insert('movies', [
            'id' => $movie->getId()->toString(),
            'public_id' => $movie->getPublicId()->toString(),
            'library_id' => $movie->getLibraryId()->toString(),
            'title' => $title,
            'created_at' => '2026-11-30T12:00:00+00:00',
            'updated_at' => '2026-11-30T12:00:00+00:00',
        ]);

        return $movie;
    }

    private function activity(Uuid $member, ?Movie $movie, string $playedAt, int $plays = 1): void
    {
        $this->connection->insert('media_activities', [
            'id' => Uuid::v7()->toString(),
            'public_id' => new PublicId()->toString(),
            'user_id' => $member->toString(),
            'activity_type' => 'play',
            'movie_id' => $movie?->getId()->toString(),
            'play_count' => $plays,
            'last_played_at' => $playedAt,
            'created_at' => $playedAt,
            'updated_at' => $playedAt,
        ]);
    }
}
