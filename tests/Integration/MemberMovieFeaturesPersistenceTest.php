<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Infrastructure\Doctrine\Query\MovieHistoryReadQuery;
use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\Command\ToggleLoveCommand;
use App\Activity\Application\CommandHandler\RecordPlayHandler;
use App\Activity\Application\CommandHandler\ToggleLoveHandler;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Infrastructure\MemberMovieHistory;
use App\Activity\Infrastructure\Doctrine\MovieLove;
use App\Activity\Infrastructure\Doctrine\MovieActivityWrite;
use App\Activity\Infrastructure\Doctrine\Repository\MediaActivityRepository;
use App\Catalog\Infrastructure\MemberMovieLove;
use App\Shared\Application\Port\TransactionPortInterface;
use Doctrine\ORM\EntityManagerInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;


final class MemberMovieFeaturesPersistenceTest extends TestCase
{
    private Connection $connection;
    private string $schema;
    private Uuid $member;
    private Uuid $other;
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
        foreach (['users', 'movies', 'media_activities'] as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->connection, $table);
        }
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

    public function testLoveIsIdempotentOwnedAndPreservesHistory(): void
    {
        $movie = $this->movie('Friday movie');
        $favorites = $this->favorites();
        $scope = LibraryReadScope::unrestricted();

        $favorites->set($this->member, $scope, $movie->getPublicId(), true);
        $favorites->set($this->member, $scope, $movie->getPublicId(), true);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_activities WHERE love = TRUE'));
        self::assertSame([$movie->getPublicId()->toString() => true], $favorites->state($this->member, $scope, [$movie->getPublicId()]));
        self::assertSame([$movie->getPublicId()->toString() => false], $favorites->state($this->other, $scope, [$movie->getPublicId()]));
        self::assertSame(0, $favorites->movies($this->other, $scope, SearchOptions::create(''))->getTotal());

        $favorites->set($this->member, $scope, $movie->getPublicId(), false);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_activities'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_activities WHERE love = TRUE'));
        self::assertNull($this->connection->fetchOne('SELECT last_played_at FROM media_activities'));

    }

    public function testLoveBeforeFirstPlayPreservesLoveAndCreatesHistoryOnlyOnPlayback(): void
    {
        $movie = $this->movie('Loved before playing');
        $favorites = $this->favorites();
        $scope = LibraryReadScope::unrestricted();
        $favorites->set($this->member, $scope, $movie->getPublicId(), true);
        $history = new MemberMovieHistory(new MovieHistoryReadQuery($this->connection), $this->discovery());
        self::assertSame(0, $history->recent($this->member, $scope, SearchOptions::create(''))->getTotal());

        $manager = ArtistImportIdentityRace::entityManager($this->connection);
        $repository = new MediaActivityRepository($manager);
        $handler = new RecordPlayHandler($repository, $this->writes($manager));
        $played = $handler(new RecordPlayCommand($this->member, movieId: $movie->getId(), platform: 'web', player: 'browser'));
        self::assertSame(1, $played->getPlayCount());
        self::assertTrue($played->isLove());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_activities'));
        self::assertSame(1, $history->recent($this->member, $scope, SearchOptions::create(''))->getTotal());

        $favorites->set($this->member, $scope, $movie->getPublicId(), false);
        $reloaded = $repository->findByUuid($played->getId());
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isLove());
        self::assertSame(1, $reloaded->getPlayCount());
        self::assertNotNull($reloaded->getLastPlayedAt());
        $toggle = new ToggleLoveHandler($repository, $this->writes($manager));
        self::assertTrue($toggle(new ToggleLoveCommand($played->getId()))->isLove());
        self::assertSame([$movie->getPublicId()->toString() => true], $favorites->state($this->member, $scope, [$movie->getPublicId()]));
    }

    public function testExistingMovieLoveAndPlaybackMetadataSurviveExplicitWritesAndRetries(): void
    {
        $movie = $this->movie('Existing loved movie');
        $other = $this->movie('New loved movie');
        $this->activity($this->member, $movie, '2026-11-01T18:00:00+00:00');
        $this->connection->executeStatement(
            'UPDATE media_activities SET love = TRUE, play_count = 7 WHERE movie_id = :movie',
            ['movie' => $movie->getId()->toString()],
        );
        $scope = LibraryReadScope::unrestricted();
        $favorites = $this->favorites();
        $favorites->set($this->member, $scope, $other->getPublicId(), true);
        $favorites->set($this->member, $scope, $movie->getPublicId(), true);
        $rows = $favorites->movies($this->member, $scope, SearchOptions::create(''))->getItems();
        self::assertSame([$other, $movie], array_column($rows, 'movie'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_activities'));
        $favorites->set($this->member, $scope, $movie->getPublicId(), false);
        $row = $this->connection->fetchAssociative(
            'SELECT play_count, last_played_at, love FROM media_activities WHERE movie_id = :movie',
            ['movie' => $movie->getId()->toString()],
        );
        self::assertSame(7, $row['play_count']);
        self::assertSame('2026-11-01 18:00:00+00', $row['last_played_at']);
        self::assertFalse($row['love']);
    }

    public function testUnavailableFavoriteDoesNotConsumeAPageOrExposeState(): void
    {
        $hidden = $this->movie('Unavailable movie');
        $visible = $this->movie('Available movie');
        $favorites = $this->favorites();
        $scope = LibraryReadScope::unrestricted();
        foreach ([$hidden, $visible] as $movie) {
            $favorites->set($this->member, $scope, $movie->getPublicId(), true);
        }
        $this->visible[$hidden->getPublicId()->toString()] = false;

        $result = $favorites->movies($this->member, $scope, SearchOptions::create('', 1));
        self::assertSame(1, $result->getTotal());
        self::assertSame($visible, $result->getItems()[0]['movie']);
        self::assertSame(
            [$visible->getPublicId()->toString() => true],
            $favorites->state($this->member, $scope, [$hidden->getPublicId(), $visible->getPublicId()]),
        );
        $this->expectException(NotFoundException::class);
        $favorites->set($this->other, $scope, $hidden->getPublicId(), true);
    }

    public function testRemovingAFavoriteCanBeRetried(): void
    {
        $movie = $this->movie('One movie');
        $favorites = $this->favorites();
        $scope = LibraryReadScope::unrestricted();
        $favorites->set($this->member, $scope, $movie->getPublicId(), true);
        $favorites->set($this->member, $scope, $movie->getPublicId(), false);
        $favorites->set($this->member, $scope, $movie->getPublicId(), false);

        self::assertSame(0, $favorites->movies($this->member, $scope, SearchOptions::create(''))->getTotal());
    }

    public function testConcurrentDuplicateFavoriteRetryKeepsOneMembership(): void
    {
        $movie = $this->movie('Concurrent favorite');
        $scope = LibraryReadScope::unrestricted();
        $otherConnection = ArtistImportIdentityRace::connect($this->schema);
        $otherConnection->executeStatement("SET lock_timeout TO '50ms'");
        $otherFavorites = $this->favorites($otherConnection);
        $this->connection->beginTransaction();
        try {
            $this->favorites()->set($this->member, $scope, $movie->getPublicId(), true);
            try {
                $otherFavorites->set($this->member, $scope, $movie->getPublicId(), true);
                self::fail('The duplicate insert must wait for the first membership transaction.');
            } catch (DriverException $error) {
                self::assertSame('55P03', $error->getSQLState());
                self::assertSame(0, (int) $otherConnection->fetchOne('SELECT COUNT(*) FROM media_activities WHERE love = TRUE'));
            }
            $this->connection->commit();
            $otherFavorites->set($this->member, $scope, $movie->getPublicId(), true);
            self::assertSame(1, (int) $otherConnection->fetchOne('SELECT COUNT(*) FROM media_activities WHERE love = TRUE'));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $otherConnection->close();
        }
    }

    public function testConcurrentFirstPlayAndLoveShareTheMovieWriteLock(): void
    {
        $movie = $this->movie('Concurrent movie play');
        $manager = ArtistImportIdentityRace::entityManager($this->connection);
        $handler = new RecordPlayHandler(new MediaActivityRepository($manager), $this->writes($manager));
        $other = ArtistImportIdentityRace::connect($this->schema);
        $other->executeStatement("SET lock_timeout TO '50ms'");
        $loved = $this->favorites($other);
        $scope = LibraryReadScope::unrestricted();
        $this->connection->beginTransaction();
        try {
            $handler(new RecordPlayCommand($this->member, movieId: $movie->getId()));
            try {
                $loved->set($this->member, $scope, $movie->getPublicId(), true);
                self::fail('Love must wait until the first play has committed.');
            } catch (DriverException $error) {
                self::assertSame('55P03', $error->getSQLState());
            }
            $this->connection->commit();
            $loved->set($this->member, $scope, $movie->getPublicId(), true);
            $row = $other->fetchAssociative('SELECT play_count, love FROM media_activities');
            self::assertSame(1, $row['play_count']);
            self::assertTrue($row['love']);
            self::assertSame(1, (int) $other->fetchOne('SELECT COUNT(*) FROM media_activities'));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $other->close();
        }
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

    private function favorites(?Connection $connection = null): MemberMovieLove
    {
        $manager = ArtistImportIdentityRace::entityManager($connection ?? $this->connection);
        return new MemberMovieLove(new MovieLove($manager, new MediaActivityRepository($manager), $this->writes($manager)), $this->discovery());
    }

    private function writes(EntityManagerInterface $manager): MovieActivityWrite
    {
        $transaction = new class ($manager) implements TransactionPortInterface {
            public function __construct(private EntityManagerInterface $manager)
            {
            }

            public function run(callable $operation): mixed
            {
                return $this->manager->getConnection()->transactional(static fn (): mixed => $operation());
            }
        };
        return new MovieActivityWrite($manager, $transaction);
    }

    private function discovery(): MovieDiscoveryReadInterface
    {
        $discovery = $this->createStub(MovieDiscoveryReadInterface::class);
        $discovery->method('moviesByPublicIds')->willReturnCallback(function (array $ids): array {
            $rows = [];
            foreach ($ids as $id) {
                $key = $id->toString();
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
        });

        return $discovery;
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

    private function activity(Uuid $member, ?Movie $movie, string $playedAt): void
    {
        $this->connection->insert('media_activities', [
            'id' => Uuid::v7()->toString(),
            'public_id' => new PublicId()->toString(),
            'user_id' => $member->toString(),
            'activity_type' => 'play',
            'movie_id' => $movie?->getId()->toString(),
            'last_played_at' => $playedAt,
            'created_at' => $playedAt,
            'updated_at' => $playedAt,
        ]);
    }
}
