<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Favorites\Domain\Model\UserFavorite;
use App\Favorites\Domain\Model\UserFavoriteState;
use App\Favorites\Domain\ValueObject\FavoriteType;
use App\Favorites\Infrastructure\Doctrine\Repository\UserFavoriteRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\AlbumMergeRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\ArtistMergeRace;
use App\Tests\Fixtures\Catalog\RetagLockRace;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;

/**
 * A user holds one favorite of an item (uniq_user_favorites_user_id_entity_type_entity_public_id).
 * An add of a favorite the user does not hold yet inserts it with ON CONFLICT DO NOTHING on that
 * key, so two adds of one favorite, and an add of an artist or album that a merge is moving the
 * user's favorite onto, answer as a repeated add does instead of failing on the key. Under READ
 * COMMITTED the insert waits for a transaction that holds an uncommitted row under the key: once
 * that commits, the insert stores nothing and the add answers with the committed favorite, read in
 * a statement of its own; once it rolls back, the add stores its own.
 *
 * Each test holds the competing row uncommitted in the test session while the add runs in a child
 * process through the production handler, waits until the child waits for it, then ends the
 * transaction. The tables copy the migrated ones without their PGroonga indexes or triggers.
 */
final class FavoriteAddRaceTest extends TestCase
{
    private Connection $writer;
    private Connection $observer;
    private string $schema;
    private string $tag;
    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->tag = random_bytes(4) |> bin2hex(...);
        $this->schema = 'favorite_add_race_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // The re-read after the insert sees the competing commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        // Every table either merge writes, so none of their statements reaches the shared public schema.
        AlbumMergeRace::copyTables($this->observer);

        $this->writer = ArtistImportIdentityRace::connect($this->schema);
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        foreach ($this->children as $child) {
            // The test failed while the child ran; its own failure is the one to report.
            try {
                ArtistImportIdentityRace::finish($child);
            } catch (\RuntimeException|\JsonException) {
            }
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
        $coverDirectory = isset($this->tag) ? AlbumMergeRace::storage() . '/images/album/' . $this->tag : null;
        if ($coverDirectory !== null && is_dir($coverDirectory)) {
            array_map(unlink(...), glob($coverDirectory . '/*') ?: []);
            rmdir($coverDirectory);
        }
    }

    /**
     * Another add of the same favorite has stored it and not committed. This add waits for it,
     * and once it commits answers with that favorite; the user holds the one.
     */
    public function testAnAddThatWaitedOnAnUncommittedAddOfTheSameFavoriteAnswersWithItOnceItCommits(): void
    {
        $listener = (new Uuid())->toString();
        $album = (new PublicId())->toString();
        $this->writer->beginTransaction();
        $held = $this->storeFavorite($this->writer, $listener, 'album', $album);

        $add = $this->startAdd($listener, 'album', $album);
        self::assertSame('transactionid', RetagLockRace::awaitLockWait($this->observer, $add)['waitsOn'], 'The add waits for the other add to end.');
        $this->writer->commit();

        self::assertSame(['publicId' => $held], $this->finish($add));
        self::assertSame([$held], $this->favoritesOf($listener, 'album', $album));
    }

    /** The other add rolls back instead, and this add, which waited for it, stores its own favorite. */
    public function testAnAddThatWaitedOnAnAddThatRolledBackStoresItsOwnFavorite(): void
    {
        $listener = (new Uuid())->toString();
        $song = (new PublicId())->toString();
        $this->writer->beginTransaction();
        $rolledBack = $this->storeFavorite($this->writer, $listener, 'song', $song);

        $add = $this->startAdd($listener, 'song', $song);
        self::assertSame('transactionid', RetagLockRace::awaitLockWait($this->observer, $add)['waitsOn'], 'The add waits for the other add to end.');
        $this->writer->rollBack();

        $answer = $this->finish($add);
        self::assertIsString($answer['publicId'] ?? null, json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertNotSame($rolledBack, $answer['publicId']);
        self::assertSame([$answer['publicId']], $this->favoritesOf($listener, 'song', $song));
    }

    /**
     * A user who favorited the source artist favorites the target while a merge of the two has
     * moved that favorite onto the target and not committed. The add waits for the merge, and once
     * it commits answers with the moved favorite; the user holds that one favorite of the target.
     */
    public function testAnAddOfTheTargetWhileAnArtistMergeMovesTheUsersFavoriteOntoItAnswersWithTheMovedFavorite(): void
    {
        $source = $this->storeArtist('HeadHunterz');
        $target = $this->storeArtist('Headhunterz');
        $listener = (new Uuid())->toString();
        $moved = $this->storeFavorite($this->observer, $listener, 'artist', $this->publicIdOf('artists', $source));
        $targetPublicId = $this->publicIdOf('artists', $target);
        $merges = ArtistImportIdentityRace::entityManager($this->writer) |> ArtistMergeRace::merges(...);

        $this->writer->beginTransaction();
        $merges->lock([Uuid::fromString($source), Uuid::fromString($target)]);
        $removal = $merges->merge(Uuid::fromString($source), Uuid::fromString($target));
        $add = $this->startAdd($listener, 'artist', $targetPublicId);
        self::assertSame('transactionid', RetagLockRace::awaitLockWait($this->observer, $add)['waitsOn'], 'The add waits for the merge to commit.');
        $this->writer->commit();

        self::assertSame([], $removal->imagesToDiscard);
        self::assertSame(['publicId' => $moved], $this->finish($add));
        self::assertSame([$moved], $this->favoritesOf($listener, 'artist', $targetPublicId));
    }

    /**
     * The same while an album merge holds the favorite it moved onto the target album, before its
     * commit.
     */
    public function testAnAddOfTheTargetWhileAnAlbumMergeMovesTheUsersFavoriteOntoItAnswersWithTheMovedFavorite(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $listener = (new Uuid())->toString();
        $movedId = AlbumMergeRace::favorite($this->observer, $listener, $seed['source']);
        $moved = (string) $this->observer->fetchOne('SELECT public_id FROM user_favorites WHERE id = ?', [$movedId]);
        $targetPublicId = $this->publicIdOf('albums', $seed['target']);
        $add = null;

        $merged = AlbumMergeRace::merge(
            ArtistImportIdentityRace::entityManager($this->writer),
            $seed['target'],
            $seed['source'],
            function () use (&$add, $listener, $targetPublicId): void {
                $add = $this->startAdd($listener, 'album', $targetPublicId);
                self::assertSame('transactionid', RetagLockRace::awaitLockWait($this->observer, $add)['waitsOn'], 'The add waits for the merge to commit.');
            },
        );

        self::assertSame(['merged' => $seed['target']], $merged);
        self::assertNotNull($add);
        self::assertSame(['publicId' => $moved], $this->finish($add));
        self::assertSame([$moved], $this->favoritesOf($listener, 'album', $targetPublicId));
    }

    /**
     * The insert stores the favorite with the times the domain object carries, to the microsecond,
     * and stores nothing for another favorite of the same item.
     */
    public function testTheInsertStoresTheFavoritesOwnTimesAndNothingForASecondFavoriteOfTheItem(): void
    {
        $repository = new UserFavoriteRepository(ArtistImportIdentityRace::entityManager($this->writer));
        $favorite = $this->favorite(new Uuid(), new PublicId(), new DateTimeImmutable('2026-11-01 10:00:00.123456+00:00'), new DateTimeImmutable('2026-11-02 11:30:00.654321+01:00'));

        self::assertTrue($repository->insertUnlessStored($favorite));
        self::assertFalse($repository->insertUnlessStored(UserFavorite::create($favorite->getUserId(), FavoriteType::Song, $favorite->getEntityPublicId())));
        self::assertSame(
            [[$favorite->getPublicId()->toString(), '2026-11-01 10:00:00.123456+00', '2026-11-02 10:30:00.654321+00']],
            $this->observer->fetchAllNumeric('SELECT public_id, created_at::text, updated_at::text FROM user_favorites WHERE user_id = ?', [$favorite->getUserId()->toString()]),
        );
    }

    /** The insert yields only to the user's favorite of the item: a favorite whose public ID is taken fails on that key. */
    public function testAFavoriteWhosePublicIdIsTakenFailsOnThatKey(): void
    {
        $repository = new UserFavoriteRepository(ArtistImportIdentityRace::entityManager($this->writer));
        $stored = UserFavorite::create(new Uuid(), FavoriteType::Song, (new PublicId())->toString());
        self::assertTrue($repository->insertUnlessStored($stored));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('uniq_user_favorites_public_id');

        $repository->insertUnlessStored($this->favorite(new Uuid(), $stored->getPublicId(), new DateTimeImmutable(), new DateTimeImmutable()));
    }

    private function favorite(Uuid $userId, PublicId $publicId, DateTimeImmutable $createdAt, DateTimeImmutable $updatedAt): UserFavorite
    {
        return UserFavorite::reconstitute(new UserFavoriteState(
            id: new Uuid(),
            publicId: $publicId,
            userId: $userId,
            entityType: FavoriteType::Song,
            entityPublicId: (new PublicId())->toString(),
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        ));
    }

    /**
     * Starts the child's add of the user's favorite of the item.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startAdd(string $userId, string $type, string $item): array
    {
        $application = 'favorite_add_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Favorites/favorite-add.php', $this->schema, $application, $userId, $type, $item],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);
        $child = ['process' => $process, 'output' => $output, 'application' => $application];
        $this->children[] = $child;

        return $child;
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed> what the child printed once it ended
     */
    private function finish(array $child): array
    {
        $this->children = array_values(array_filter($this->children, static fn (array $running): bool => $running['application'] !== $child['application']));

        return ArtistImportIdentityRace::finish($child, $this->observer);
    }

    private function storeFavorite(Connection $connection, string $userId, string $type, string $item): string
    {
        $publicId = (new PublicId())->toString();
        $connection->executeStatement(
            "INSERT INTO user_favorites (id, public_id, user_id, entity_type, entity_public_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, '2026-11-01 10:00:00.123456+00', '2026-11-01 10:00:00.123456+00')",
            [(new Uuid())->toString(), $publicId, $userId, $type, $item],
        );

        return $publicId;
    }

    private function storeArtist(string $name): string
    {
        $id = (new Uuid())->toString();
        $this->observer->executeStatement(
            'INSERT INTO artists (id, public_id, name, created_at, updated_at) VALUES (?, ?, ?, now(), now())',
            [$id, (new PublicId())->toString(), $name . ' ' . $this->tag],
        );

        return $id;
    }

    /** @param 'albums'|'artists' $table */
    private function publicIdOf(string $table, string $id): string
    {
        return (string) $this->observer->fetchOne('SELECT public_id FROM ' . $table . ' WHERE id = ?', [$id]);
    }

    /** @return list<string> the public IDs of the user's favorites of the item */
    private function favoritesOf(string $userId, string $type, string $item): array
    {
        return $this->observer->fetchFirstColumn(
            'SELECT public_id FROM user_favorites WHERE user_id = ? AND entity_type = ? AND entity_public_id = ? ORDER BY public_id',
            [$userId, $type, $item],
        ) |> (static fn (array $publicIds): array => array_map(strval(...), $publicIds));
    }
}
