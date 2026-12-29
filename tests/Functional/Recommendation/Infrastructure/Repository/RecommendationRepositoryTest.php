<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recommendation\Infrastructure\Repository;

use App\Auth\Domain\Model\User;
use App\Recommendation\Application\Port\ComparedSongsInterface;
use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Recommendation\Domain\ValueObject\RecommendationOrigin;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\InsertsCatalogItems;
use App\Tests\Fixtures\QuickPassword;
use App\Tests\Functional\TestCase;
use RuntimeException;

final class RecommendationRepositoryTest extends TestCase
{
    use InsertsCatalogItems;

    private RecommendationRepositoryInterface $recommendationRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $container = static::getContainer();
        $this->recommendationRepository = $container->get(RecommendationRepositoryInterface::class);
    }

    private function createAndPersistUser(): User
    {
        $user = User::register(
            new Email('rec-test-' . (random_bytes(4) |> bin2hex(...)) . '@baander.app'),
            QuickPassword::hash('password'),
            'Recommendation Test User',
        );
        $this->userRepository->save($user);

        $persisted = $this->userRepository->findByUuid($user->getId());
        $this->assertSame($user->getId()->toString(), $persisted->getId()->toString());
        $this->assertSame($user->getEmail(), $persisted->getEmail());

        return $persisted;
    }

    // --- Happy path: save and findByUuid ---

    public function testSaveCreatesNewRecommendation(): void
    {
        $recommendation = Recommendation::create(
            sourceType: 'song',
            sourceId: 'song-001',
            targetType: 'song',
            targetId: 'song-002',
            score: 85,
        );

        $this->recommendationRepository->save($recommendation);

        $found = $this->recommendationRepository->findByUuid($recommendation->getId());

        $this->assertNotNull($found);
        $this->assertSame($recommendation->getId()->toString(), $found->getId()->toString());
        $this->assertSame('song-001', $found->getSourceId());
        $this->assertSame('song-002', $found->getTargetId());
        $this->assertSame(85.0, $found->getScore());
        $this->assertSame('default', $found->getName());
        $this->assertNull($found->getPosition());
        $this->assertNull($found->getUserId());
    }

    // --- Happy path: save with userId ---

    public function testSavePreservesUserAssociation(): void
    {
        $user = $this->createAndPersistUser();

        $recommendation = Recommendation::create(
            sourceType: 'song',
            sourceId: 'song-100',
            targetType: 'song',
            targetId: 'song-200',
            score: 90,
            userId: $user->getId(),
        );

        $this->recommendationRepository->save($recommendation);

        $found = $this->recommendationRepository->findByUuid($recommendation->getId());

        $this->assertNotNull($found);
        $this->assertSame($user->getId()->toString(), $found->getUserId()?->toString());
    }

    // --- Happy path: update existing via save ---

    public function testSaveUpdatesExistingRecommendation(): void
    {
        $recommendation = Recommendation::create(
            sourceType: 'album',
            sourceId: 'album-001',
            targetType: 'album',
            targetId: 'album-002',
            score: 50,
            name: 'default',
            position: 1,
        );

        $this->recommendationRepository->save($recommendation);

        // Reconstitute with updated fields (same ID = update)
        $updated = Recommendation::reconstitute(
            $recommendation->getId(),
            'custom-name',
            (string) $recommendation->getSourceType(),
            $recommendation->getSourceId(),
            (string) $recommendation->getTargetType(),
            $recommendation->getTargetId(),
            95.0,
            10,
            null,
            $recommendation->getCreatedAt(),
            $recommendation->getUpdatedAt(),
        );

        $this->recommendationRepository->save($updated);

        $found = $this->recommendationRepository->findByUuid($recommendation->getId());

        $this->assertNotNull($found);
        $this->assertSame($recommendation->getId()->toString(), $found->getId()->toString());
        $this->assertSame('custom-name', $found->getName());
        $this->assertSame(95.0, $found->getScore());
        $this->assertSame(10, $found->getPosition());
    }

    // --- Happy path: saveMany ---

    public function testSaveManyPersistsAllRecommendations(): void
    {
        $recommendations = [];
        for ($i = 0; $i < 150; $i++) {
            $recommendations[] = Recommendation::create(
                sourceType: 'song',
                sourceId: 'batch-source-' . (random_bytes(2) |> bin2hex(...)) . '-' . $i,
                targetType: 'song',
                targetId: 'batch-target-' . $i,
                score: $i,
            );
        }

        $this->recommendationRepository->saveMany($recommendations);

        // Verify a sample of the persisted entities
        foreach ([0, 50, 149] as $index) {
            $found = $this->recommendationRepository->findByUuid($recommendations[$index]->getId());
            $this->assertNotNull($found, "Recommendation at index {$index} should exist");
            $this->assertSame((float) $index, $found->getScore());
        }
    }

    // --- Happy path: saveMany entities can be queried individually ---

    public function testSaveManyEntitiesCanBeQueriedIndividually(): void
    {
        $recommendations = [
            Recommendation::create('song', 'src-a-' . (random_bytes(4) |> bin2hex(...)), 'song', 'tgt-a', 10),
            Recommendation::create('song', 'src-b-' . (random_bytes(4) |> bin2hex(...)), 'song', 'tgt-b', 20),
        ];

        $this->recommendationRepository->saveMany($recommendations);

        foreach ($recommendations as $rec) {
            $found = $this->recommendationRepository->findByUuid($rec->getId());
            $this->assertNotNull($found);
            $this->assertSame($rec->getTargetId(), $found->getTargetId());
        }
    }

    // --- Happy path: findBySource with limit ---

    public function testFindBySourceReturnsResultsSortedByScoreAndRespectsLimit(): void
    {
        $sourceType = 'song';
        $sourceId = 'findby-src-' . (random_bytes(4) |> bin2hex(...));

        for ($i = 0; $i < 5; $i++) {
            $rec = Recommendation::create(
                sourceType: $sourceType,
                sourceId: $sourceId,
                targetType: 'song',
                targetId: 'target-' . $i,
                score: $i * 10,
            );
            $this->recommendationRepository->save($rec);
        }

        $results = $this->recommendationRepository->findBySource($sourceType, $sourceId, null, 'default', 3);

        $this->assertCount(3, $results);
        $this->assertSame(40.0, $results[0]->getScore());
        $this->assertSame(30.0, $results[1]->getScore());
        $this->assertSame(20.0, $results[2]->getScore());
    }

    // --- Happy path: findBySource with name filter ---

    public function testFindBySourceFiltersByName(): void
    {
        $sourceId = 'name-filter-src-' . (random_bytes(4) |> bin2hex(...));

        $rec1 = Recommendation::create('song', $sourceId, 'song', 'tgt-1', 50, name: 'default');
        $rec2 = Recommendation::create('song', $sourceId, 'song', 'tgt-2', 60, name: 'custom');

        $this->recommendationRepository->saveMany([$rec1, $rec2]);

        $defaultResults = $this->recommendationRepository->findBySource('song', $sourceId, null, 'default');
        $customResults = $this->recommendationRepository->findBySource('song', $sourceId, null, 'custom');

        $this->assertCount(1, $defaultResults);
        $this->assertSame('tgt-1', $defaultResults[0]->getTargetId());

        $this->assertCount(1, $customResults);
        $this->assertSame('tgt-2', $customResults[0]->getTargetId());
    }

    // --- Happy path: findTargeting with limit ---

    public function testFindTargetingReturnsResultsSortedByScoreAndRespectsLimit(): void
    {
        $targetId = 'findby-tgt-' . (random_bytes(4) |> bin2hex(...));

        for ($i = 0; $i < 5; $i++) {
            $rec = Recommendation::create(
                sourceType: 'song',
                sourceId: 'source-' . $i,
                targetType: 'song',
                targetId: $targetId,
                score: $i * 10,
            );
            $this->recommendationRepository->save($rec);
        }

        $results = $this->recommendationRepository->findTargeting('song', $targetId, null, 2);

        $this->assertCount(2, $results);
        $this->assertSame(40.0, $results[0]->getScore());
        $this->assertSame(30.0, $results[1]->getScore());
    }

    // --- Happy path: findForUser with limit ---

    public function testFindForUserReturnsOnlyUserRecommendationsAndRespectsLimit(): void
    {
        $user = $this->createAndPersistUser();

        for ($i = 0; $i < 5; $i++) {
            $rec = Recommendation::create(
                sourceType: 'song',
                sourceId: $this->song()->toString(),
                targetType: 'song',
                targetId: $this->song()->toString(),
                score: $i * 10,
                userId: $user->getId(),
                origin: RecommendationOrigin::Member,
            );
            $this->recommendationRepository->save($rec);
        }

        // A row of no user appears where the user's own rows start from its source.
        $own = $this->recommendationRepository->findForUser($user->getId(), 1, administrator: true)[0];
        $this->recommendationRepository->save(Recommendation::create('song', $own->getSourceId(), 'song', $this->song()->toString(), 99));
        $this->recommendationRepository->save(Recommendation::create('song', $this->song()->toString(), 'song', $this->song()->toString(), 99));

        $results = $this->recommendationRepository->findForUser($user->getId(), 4, administrator: true);

        self::assertSame([99.0, 40.0, 30.0, 20.0], array_map(static fn (Recommendation $result): float => $result->getScore(), $results));
    }

    // --- Happy path: findForUser clamps oversized limit ---

    public function testFindForUserClampsOversizedLimit(): void
    {
        $user = $this->createAndPersistUser();

        for ($i = 0; $i < 5; $i++) {
            $rec = Recommendation::create(
                sourceType: 'song',
                sourceId: $this->song()->toString(),
                targetType: 'song',
                targetId: $this->song()->toString(),
                score: $i * 10,
                userId: $user->getId(),
                origin: RecommendationOrigin::Member,
            );
            $this->recommendationRepository->save($rec);
        }

        // Request 999, should be clamped to 200, but only 5 exist
        $results = $this->recommendationRepository->findForUser($user->getId(), 999, administrator: true);

        $this->assertCount(5, $results);
    }

    public function testItemsThatAreGoneTakeNoPlace(): void
    {
        $user = $this->createAndPersistUser();
        [$song, $other, $album] = [$this->song()->toString(), $this->song()->toString(), $this->album($this->library())->toString()];
        $gone = Uuid::v7()->toString();
        $store = function (string $sourceType, string $sourceId, string $targetType, string $targetId, float $score) use ($user): string {
            $row = Recommendation::create($sourceType, $sourceId, $targetType, $targetId, $score, $user->getId(), origin: RecommendationOrigin::Member);
            $this->recommendationRepository->save($row);

            return $row->getId()->toString();
        };
        $store('song', $gone, 'song', $song, 9);
        $store('song', $song, 'song', $gone, 8);
        $store('song', $song, 'album', $gone, 7);
        $store('artist', $gone, 'album', $album, 6);
        $first = $store('song', $song, 'album', $album, 0.5);
        $second = $store('song', $song, 'song', $other, 0.4);
        $another = $this->createAndPersistUser();
        $this->recommendationRepository->save(Recommendation::create('song', $song, 'song', $gone, 1, $another->getId(), origin: RecommendationOrigin::Member));
        $this->recommendationRepository->save(Recommendation::create('song', $song, 'song', $gone, 1, $user->getId(), 'genre'));

        $shown = $this->recommendationRepository->findForUser($user->getId(), 2, administrator: true);
        self::assertSame([$first, $second], array_map(static fn (Recommendation $row): string => $row->getId()->toString(), $shown));

        self::assertSame(4, $this->recommendationRepository->deleteMemberRowsOfMissingItems($user->getId()));
        self::assertSame(2, $this->recommendationRepository->countWrittenByMember($user->getId()));
        self::assertSame(1, $this->recommendationRepository->countWrittenByMember($another->getId()));
    }

    public function testAnItemThatIsGoneIsNotHeld(): void
    {
        $user = $this->createAndPersistUser()->getId();
        $id = $this->movie()->toString();
        $row = static fn (string $type): Recommendation => Recommendation::create($type, $id, 'movie', $id, 1, $user);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $held = $row('movie') |> $this->recommendationRepository->holdItems(...);
        // No video has the ID of the movie.
        $gone = $row('video') |> $this->recommendationRepository->holdItems(...);
        $connection->rollBack();
        self::assertSame([true, false], [$held, $gone]);
    }

    /** What a run forgets: the generator's rows of songs that are gone, whoever they are for. */
    public function testTheGeneratorsRowsOfMissingSongsAreFoundAndDeleted(): void
    {
        $songs = static::getContainer()->get(ComparedSongsInterface::class);
        $user = $this->createAndPersistUser()->getId();
        [$song, $other] = [$this->song()->toString(), $this->song()->toString()];
        [$gone, $goneToo, $members] = [Uuid::v7()->toString(), Uuid::v7()->toString(), Uuid::v7()->toString()];
        $this->recommendationRepository->saveMany([
            Recommendation::create('song', $gone, 'song', $song, 1, name: 'genre'),
            Recommendation::create('song', $song, 'song', $goneToo, 1, $user, 'collaborative'),
            Recommendation::create('song', $song, 'song', $other, 1, name: 'genre'),
            Recommendation::create('song', $song, 'song', $members, 1, $user, origin: RecommendationOrigin::Member),
        ]);

        $missing = $songs->missing();
        self::assertContains($gone, $missing);
        self::assertContains($goneToo, $missing);
        self::assertNotContains($members, $missing);
        self::assertNotContains($song, $missing);
        $this->recommendationRepository->deleteGeneratedOfSongs([$gone, $goneToo]);

        self::assertSame([], array_intersect([$gone, $goneToo], $songs->missing()));
        $targets = array_map(static fn (Recommendation $row): string => $row->getTargetId(), [
            ...$this->recommendationRepository->findBySource('song', $song, null, 'genre'),
            ...$this->recommendationRepository->findBySource('song', $song, null),
        ]);
        self::assertSame([$other, $members], $targets);
    }

    // --- Edge case: save with non-existent userId throws RuntimeException ---

    public function testSaveWithNonExistentUserIdThrowsException(): void
    {
        $fakeUserId = new Uuid();

        $recommendation = Recommendation::create(
            sourceType: 'song',
            sourceId: 'bad-user-src',
            targetType: 'song',
            targetId: 'bad-user-tgt',
            score: 50.0,
            userId: $fakeUserId,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('User with ID');

        $this->recommendationRepository->save($recommendation);
    }

    // --- Edge case: findByUuid with non-existent UUID ---

    public function testFindByUuidWithNonExistentUuidReturnsNull(): void
    {
        $result = $this->recommendationRepository->findByUuid(new Uuid());

        $this->assertNull($result);
    }

    // --- Edge case: delete non-existent recommendation ---

    public function testDeleteNonExistentRecommendationIsSilentNoOp(): void
    {
        $recommendation = Recommendation::create(
            sourceType: 'song',
            sourceId: 'ghost-src',
            targetType: 'song',
            targetId: 'ghost-tgt',
            score: 10,
        );

        // Never saved, so entity does not exist
        $this->recommendationRepository->delete($recommendation);

        // The unsaved recommendation remains absent after the no-op delete.
        $this->assertNull($this->recommendationRepository->findByUuid($recommendation->getId()));
    }

    // --- Integration: deleteBySource ---

    public function testDeleteBySourceRemovesAllMatchingRecommendations(): void
    {
        $sourceId = 'del-src-' . (random_bytes(4) |> bin2hex(...));

        $recs = [
            Recommendation::create('song', $sourceId, 'song', 'del-tgt-1', 10),
            Recommendation::create('song', $sourceId, 'song', 'del-tgt-2', 20),
            Recommendation::create('song', $sourceId, 'album', 'del-tgt-3', 30),
        ];
        $this->recommendationRepository->saveMany($recs);

        // Create a recommendation with different sourceId that should NOT be deleted
        $otherRec = Recommendation::create('song', 'other-src-' . (random_bytes(4) |> bin2hex(...)), 'song', 'other-tgt', 40);
        $this->recommendationRepository->save($otherRec);

        $this->recommendationRepository->deleteBySource('song', $sourceId);

        $remaining = $this->recommendationRepository->findBySource('song', $sourceId, null);
        $this->assertCount(0, $remaining);

        $otherFound = $this->recommendationRepository->findByUuid($otherRec->getId());
        $this->assertNotNull($otherFound);
    }

    // --- Integration: delete existing recommendation ---

    public function testDeleteExistingRecommendation(): void
    {
        $recommendation = Recommendation::create(
            sourceType: 'song',
            sourceId: 'del-existing-src-' . (random_bytes(4) |> bin2hex(...)),
            targetType: 'song',
            targetId: 'del-existing-tgt',
            score: 42,
        );

        $this->recommendationRepository->save($recommendation);

        $found = $this->recommendationRepository->findByUuid($recommendation->getId());
        $this->assertNotNull($found);

        $this->recommendationRepository->delete($recommendation);

        $found = $this->recommendationRepository->findByUuid($recommendation->getId());
        $this->assertNull($found);
    }

    // --- Integration: findBySource returns empty array when no results ---

    public function testFindBySourceReturnsEmptyArrayWhenNoResults(): void
    {
        $results = $this->recommendationRepository->findBySource('nonexistent', 'nonexistent', null);

        $this->assertSame([], $results);
    }

    // --- Integration: findTargeting returns empty array when no results ---

    public function testFindTargetingReturnsEmptyArrayWhenNoResults(): void
    {
        $results = $this->recommendationRepository->findTargeting('nonexistent', 'nonexistent', null);

        $this->assertSame([], $results);
    }

    // --- Integration: findForUser returns empty array when no results ---

    public function testFindForUserReturnsEmptyArrayWhenNoResults(): void
    {
        $results = $this->recommendationRepository->findForUser(new Uuid());

        $this->assertSame([], $results);
    }
}
