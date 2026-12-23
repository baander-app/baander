<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Domain\Model\PersonalMovieCollection;
use App\Catalog\Infrastructure\Doctrine\Repository\PersonalMovieCollectionRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class PersonalMovieCollectionPersistenceTest extends TestCase
{
    private Connection $connection;
    private EntityManager $manager;
    private string $schema;
    private Uuid $owner;
    private Uuid $library;
    private PersonalMovieCollectionRepository $repository;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to migrated disposable PostgreSQL.');
        }
        $this->schema = 'movie_collection_' . bin2hex(random_bytes(6));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FixtureTables::copy($this->connection, [
            'users',
            'libraries',
            'movies',
            'personal_movie_collections',
            'personal_movie_collection_items',
            'query_change_inbox',
        ]);
        FixtureTables::copyTriggers($this->connection, ['personal_movie_collections']);
        $this->manager = ArtistImportIdentityRace::entityManager($this->connection);
        $this->repository = new PersonalMovieCollectionRepository($this->manager);
        $this->owner = Uuid::v7();
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, created_at, updated_at) VALUES (?, ?, 'Owner', now(), now())",
            [$this->owner, new PublicId()],
            ['uuid', 'public_id'],
        );
        $this->library = Uuid::v7();
        $this->connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at) VALUES (?, ?, 'Movies', 'movies', '/media/movies', 'movie', now(), now())",
            [$this->library, new PublicId()],
            ['uuid', 'public_id'],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->manager->clear();
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testMembershipAndVisibleOrderSurviveReloadAndMovieDeletion(): void
    {
        $first = $this->movie();
        $hidden = $this->movie();
        $last = $this->movie();
        $collection = PersonalMovieCollection::create($this->owner, 'Friday Picks');
        $collection->add($first);
        $collection->add($hidden);
        $collection->add($last);
        $this->repository->save($collection);
        $this->manager->clear();
        $this->connection->transactional(function () use ($collection, $first, $last): void {
            $saved = $this->repository->findOwned($this->owner, $collection->publicId(), true);
            self::assertNotNull($saved);
            $saved->reorder([$last, $first], [$first, $last]);
            $this->repository->save($saved);
        });
        $this->manager->clear();
        $saved = $this->repository->findOwned($this->owner, $collection->publicId());
        self::assertSame([$last->toString(), $hidden->toString(), $first->toString()], $saved?->movieIds());
        $this->connection->executeStatement('DELETE FROM movies WHERE public_id = :id', ['id' => $hidden->toString()]);
        $this->manager->clear();
        $saved = $this->repository->findOwned($this->owner, $collection->publicId());
        self::assertSame([$last->toString(), $first->toString()], $saved?->movieIds());
        self::assertSame(1, $this->repository->searchOwned($this->owner, SearchOptions::create('Friday'))->getTotal());
    }

    public function testOwnershipAndCollectionDeleteKeepMovies(): void
    {
        $movie = $this->movie();
        $collection = PersonalMovieCollection::create($this->owner, 'Friday Picks');
        $collection->add($movie);
        $this->repository->save($collection);
        self::assertNull($this->repository->findOwned(Uuid::v7(), $collection->publicId()));
        $this->connection->transactional(function () use ($collection): void {
            $saved = $this->repository->findOwned($this->owner, $collection->publicId(), true);
            self::assertNotNull($saved);
            $this->repository->delete($saved);
        });
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM movies'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM personal_movie_collection_items'));
    }

    public function testRollbackDiscardsACollectionAndMembership(): void
    {
        $movie = $this->movie();
        $collection = PersonalMovieCollection::create($this->owner, 'Friday Picks');
        $collection->add($movie);
        $this->connection->beginTransaction();
        $this->repository->save($collection);
        $this->connection->rollBack();
        $this->manager->clear();
        self::assertNull($this->repository->findOwned($this->owner, $collection->publicId()));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM personal_movie_collection_items'));
    }

    public function testConcurrentWriterWaitsOnTheCollectionParent(): void
    {
        $collection = PersonalMovieCollection::create($this->owner, 'Friday Picks');
        $this->repository->save($collection);
        $other = ArtistImportIdentityRace::connect($this->schema);
        $otherManager = ArtistImportIdentityRace::entityManager($other);
        $otherRepository = new PersonalMovieCollectionRepository($otherManager);
        $this->connection->beginTransaction();
        try {
            $locked = $this->repository->findOwned($this->owner, $collection->publicId(), true);
            self::assertNotNull($locked);
            $locked->rename('Weekend Picks');
            $this->repository->save($locked);
            $other->beginTransaction();
            $other->executeStatement("SET LOCAL lock_timeout = '100ms'");
            try {
                $otherRepository->findOwned($this->owner, $collection->publicId(), true);
                self::fail('A concurrent writer must wait for the collection lock.');
            } catch (DriverException $error) {
                self::assertSame('55P03', $error->getSQLState());
                $other->rollBack();
            }
            $this->connection->commit();
            $other->beginTransaction();
            $reloaded = $otherRepository->findOwned($this->owner, $collection->publicId(), true);
            self::assertNotNull($reloaded);
            self::assertSame('Weekend Picks', $reloaded->getName());
            self::assertSame($locked->revision(), $reloaded->revision());
            $other->commit();
        } finally {
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $other->close();
        }
    }

    private function movie(): PublicId
    {
        $id = new PublicId();
        $this->connection->executeStatement(
            "INSERT INTO movies (id, public_id, library_id, title, created_at, updated_at) VALUES (?, ?, ?, 'Movie', now(), now())",
            [Uuid::v7(), $id, $this->library],
            ['uuid', 'public_id', 'uuid'],
        );
        return $id;
    }
}
