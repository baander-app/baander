<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Recommendation\Application\Command\GenerateRecommendationsCommand;
use App\Recommendation\Application\Command\SaveRecommendationCommand;
use App\Recommendation\Application\CommandHandler\CreateRecommendationHandler;
use App\Recommendation\Application\DTO\RecommendationGenerationResult;
use App\Recommendation\Application\Port\RecommendationPublicIdentityInterface;
use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Recommendation\Domain\ValueObject\RecommendationOrigin;
use App\Recommendation\Domain\ValueObject\RecommendationType;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final class RecommendationControllerTest extends TestCase
{
    private RecommendationRepositoryInterface $recommendations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recommendations = static::getContainer()->get(RecommendationRepositoryInterface::class);
    }

    public function testPublicReferencesRoundTripWithoutInternalIds(): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [$target, $targetPublic] = $this->song($user);
        $rec = Recommendation::create('song', $source, 'song', $target, 0.9, $user->getId());
        $this->recommendations->save($rec);
        foreach (['/api/recommendations/', '/api/recommendations/source/song/' . $sourcePublic, '/api/recommendations/targeting/song/' . $targetPublic] as $path) {
            $response = $this->authenticatedRequest('GET', $path, $user);
            $data = $this->assertJsonResponse($response, 200, 'data')['data'];
            self::assertCount(1, $data);
            self::assertSame($rec->getPublicId()->toString(), $data[0]['public_id']);
            self::assertSame($sourcePublic, $data[0]['source_id']);
            self::assertSame($targetPublic, $data[0]['target_id']);
            self::assertSame($user->getPublicId()->toString(), $data[0]['user_id']);
            foreach ([$source, $target, $user->getId()->toString(), $rec->getId()->toString()] as $internal) { self::assertStringNotContainsString($internal, (string) $response->getContent()); }
        }
        self::assertSame($rec->getId()->toString(), $this->recommendations->findByPublicId($rec->getPublicId())?->getId()->toString());
    }

    public function testCreationRequiresPublicReferencesAndKeepsInternalPersistence(): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [$target, $targetPublic] = $this->song($user);
        $payload = ['source_type' => 'song', 'source_id' => $sourcePublic, 'target_type' => 'song', 'target_id' => $targetPublic, 'score' => 0.9];
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $payload), 201);
        self::assertCount(1, $this->recommendations->findBySource('song', $source, null));
        $withInternalSource = array_replace($payload, ['source_id' => $source]);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $withInternalSource), 404);
        $withInternalTarget = array_replace($payload, ['target_id' => $target]);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $withInternalTarget), 404);
        self::assertCount(1, $this->recommendations->findBySource('song', $source, null));
    }

    public function testCreationAnswersTheCreatedRecommendationByItsPublicReferences(): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [, $targetPublic] = $this->song($user);

        $response = $this->authenticatedRequest('POST', '/api/recommendations/', $user, [
            'source_type' => 'song',
            'source_id' => $sourcePublic,
            'target_type' => 'song',
            'target_id' => $targetPublic,
            'score' => 0.75,
            'name' => 'evening',
            'position' => 3,
        ]);

        $data = $this->assertJsonResponse($response, 201, 'data')['data'];
        $stored = $this->recommendations->findBySource('song', $source, null, 'evening');
        self::assertCount(1, $stored);
        self::assertSame(
            [
                'public_id' => $stored[0]->getPublicId()->toString(),
                'name' => 'evening',
                'source_type' => 'song',
                'source_id' => $sourcePublic,
                'target_type' => 'song',
                'target_id' => $targetPublic,
                'score' => 0.75,
                'position' => 3,
                'user_id' => $user->getPublicId()->toString(),
            ],
            array_diff_key($data, ['created_at' => true, 'updated_at' => true]),
        );
        self::assertSame(RecommendationOrigin::Member, $stored[0]->getOrigin());
        foreach (['created_at' => $stored[0]->getCreatedAt(), 'updated_at' => $stored[0]->getUpdatedAt()] as $field => $instant) {
            $answered = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $data[$field]);
            self::assertInstanceOf(\DateTimeImmutable::class, $answered, $field);
            self::assertSame($instant->getTimestamp(), $answered->getTimestamp(), $field);
        }
    }

    public function testCreationAnswersTheRowAsAddressedWhenItsTargetTurnsInvisibleBeforeTheAnswer(): void
    {
        $user = $this->createTestUser();
        [, $sourcePublic] = $this->song($user);
        [$target, $targetPublic] = $this->song($user);
        // Access to the target's library ends once the row is stored, before the answer is built.
        $this->interleaveMemberWrite(after: fn () => $this->revokeLibraryOf($target, $user));

        $response = $this->authenticatedRequest('POST', '/api/recommendations/', $user, [
            'source_type' => 'song',
            'source_id' => $sourcePublic,
            'target_type' => 'song',
            'target_id' => $targetPublic,
            'score' => 0.5,
        ]);

        $data = $this->assertJsonResponse($response, 201, 'data')['data'];
        self::assertSame(
            [$sourcePublic, $targetPublic, $user->getPublicId()->toString()],
            [$data['source_id'], $data['target_id'], $data['user_id']],
        );
        // The listings no longer show the row.
        $listed = $this->authenticatedRequest('GET', '/api/recommendations/source/song/' . $sourcePublic, $user);
        self::assertSame([], $this->assertJsonResponse($listed, 200, 'data')['data']);
    }

    public function testAnEmptyBodyIsAValidationErrorNamingEveryRequiredField(): void
    {
        $response = $this->postJson($this->createTestUser(), '{}');

        $details = $this->assertJsonResponse($response, 422, 'error')['error']['details'] ?? [];
        self::assertSame(['score', 'source_id', 'source_type', 'target_id', 'target_type'], array_keys($details) |> self::sorted(...));
    }

    /** @return iterable<string, array{string, string}> the field and the JSON value sent for it */
    public static function valuesOutsideTheirBounds(): iterable
    {
        yield '256-character name' => ['name', '"' . str_repeat('n', 256) . '"'];
        yield 'score that overflows to infinity' => ['score', '1e400'];
        yield 'negative infinite score' => ['score', '-1e400'];
        yield 'score above the generator range' => ['score', '1.5'];
        yield 'score below the generator range' => ['score', '-0.01'];
        yield 'score sent as text' => ['score', '"0.5"'];
        yield 'position beyond the stored integer' => ['position', '2147483648'];
        yield 'unknown source type' => ['source_type', '"playlist"'];
    }

    #[DataProvider('valuesOutsideTheirBounds')]
    public function testAValueOutsideItsBoundIsAValidationErrorAndStoresNothing(string $field, string $json): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [, $targetPublic] = $this->song($user);
        $fields = ['source_type' => '"song"', 'source_id' => '"' . $sourcePublic . '"', 'target_type' => '"song"', 'target_id' => '"' . $targetPublic . '"', 'score' => '0.5', $field => $json];
        $keys = array_keys($fields);
        $body = '{' . implode(',', array_map(static fn (string $key, string $value): string => '"' . $key . '":' . $value, $keys, $fields)) . '}';

        $details = $this->assertJsonResponse($this->postJson($user, $body), 422, 'error')['error']['details'] ?? [];

        self::assertArrayHasKey($field, $details, json_encode($details, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->recommendations->findBySource('song', $source, null));
    }

    public function testTheLargestValuesValidationAcceptsAreStored(): void
    {
        $user = $this->createTestUser();
        [, $sourcePublic] = $this->song($user);
        [, $targetPublic] = $this->song($user);

        foreach (['0' => 0.0, '1' => 1.0] as $suffix => $score) {
            $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, [
                'source_type' => 'song', 'source_id' => $sourcePublic, 'target_type' => 'song', 'target_id' => $targetPublic,
                'score' => $score, 'name' => str_repeat('ø', 254) . $suffix, 'position' => 2147483647,
            ]), 201);
        }

        self::assertSame([1.0, 0.0], array_map(
            static fn (Recommendation $stored): float => $stored->getScore(),
            array_filter(
                $this->recommendations->findForUser($user->getId(), 200),
                static fn (Recommendation $stored): bool => mb_strlen($stored->getName()) === 255 && $stored->getPosition() === 2147483647,
            ) |> array_values(...),
        ));
    }

    /** Songs of one genre score 1 with each other, and there are more such rows than a page holds. */
    public function testDiscoverStartsFromTheSongsPlayedLastAndShowsEveryReason(): void
    {
        $member = $this->createTestUser();
        $songs = array_map(fn (): string => $this->song($member)[0], range(1, 30));
        [$first, $last, $target] = $songs;
        $rows = [];
        foreach ($songs as $index => $song) {
            for ($step = 1; $step <= 8; $step++) {
                $rows[] = Recommendation::create('song', $song, 'song', $songs[($index + $step) % 30], 1.0, name: 'genre');
            }
        }
        $rows[] = Recommendation::create('song', $first, 'song', $target, 0.4, name: 'content');
        $rows[] = Recommendation::create('song', $last, 'song', $songs[20], 0.3, name: 'content');
        $rows[] = Recommendation::create('song', $last, 'song', $songs[21], 0.6, name: 'content');
        $this->recommendations->saveMany($rows);
        $this->played($member, $first, 9, '-2 hours');
        $this->played($member, $last, 1, '-1 hour');

        $found = array_map(
            static fn (Recommendation $row): array => [(int) array_search($row->getSourceId(), $songs, true), $row->getName(), $row->getScore()],
            $this->recommendations->findForUser($member->getId(), 40),
        );

        self::assertCount(40, $found);
        self::assertSame([1, 'genre', 1.0], $found[0]);
        self::assertSame([[1, 'content', 0.6], [1, 'genre', 1.0], [1, 'content', 0.3]], array_slice($found, 1, 3));
        $rowsPerSong = array_column($found, 0) |> array_count_values(...);
        self::assertSame([1 => 7, 0 => 6], array_slice($rowsPerSong, 0, 2, true));
        // The songs of the newest albums fill the other 27 places, five each.
        self::assertCount(2 + 6, $rowsPerSong);

        // The song that two reasons suggest for the first one is shown once.
        $shown = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/recommendations/?limit=13', $member), 200, 'data')['data'];
        self::assertCount(12, $shown);
        self::assertSame(array_unique(array_map(static fn (array $row): string => $row['source_id'] . $row['target_id'], $shown)), array_map(static fn (array $row): string => $row['source_id'] . $row['target_id'], $shown));
    }

    public function testSongsOfALibraryTheMemberCannotOpenDoNotFillTheirPage(): void
    {
        $member = $this->createTestUser();
        $other = $this->createTestUser();
        [$hidden] = $this->song($other);
        [$hiddenTarget] = $this->song($other);
        $this->recommendations->save(Recommendation::create('song', $hidden, 'song', $hiddenTarget, 1.0, name: 'genre'));

        self::assertSame([], $this->recommendations->findForUser($member->getId(), 50));
        self::assertCount(1, $this->recommendations->findForUser($member->getId(), 50, administrator: true));

        // The five best suggestions for a song of the member's own are out of reach; the sixth is not.
        [$own] = $this->song($member);
        [$within] = $this->song($member);
        for ($place = 0; $place < 5; $place++) {
            $this->recommendations->save(Recommendation::create('song', $own, 'song', $this->song($other)[0], 1.0, name: 'genre'));
        }
        $this->recommendations->save(Recommendation::create('song', $own, 'song', $within, 0.4, name: 'genre'));

        self::assertSame([$within], array_map(static fn (Recommendation $row): string => $row->getTargetId(), $this->recommendations->findForUser($member->getId(), 50)));
    }

    public function testARepeatedRecommendationIsAConflict(): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [, $targetPublic] = $this->song($user);
        $payload = ['source_type' => 'song', 'source_id' => $sourcePublic, 'target_type' => 'song', 'target_id' => $targetPublic, 'score' => 0.5];

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $payload), 201);
        $error = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $payload), 409, 'error')['error'];

        self::assertSame('recommendation_exists', $error['details']['reason'] ?? null);
        self::assertCount(1, $this->recommendations->findBySource('song', $source, null));
    }

    public function testAMemberRowThatMeetsAGeneratedRowUnderItsKeyIsAConflict(): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [$target, $targetPublic] = $this->song($user);
        $this->storeMemberRows($user, $source, 2, null);
        // A run for the user stores the same key just before the member's insert.
        $generator = static::getContainer()->get(MessageBusInterface::class);
        $this->interleaveMemberWrite(before: static fn () => $generator->dispatch(new SaveRecommendationCommand(
            sourceType: RecommendationType::song(),
            sourceId: $source,
            targetType: RecommendationType::song(),
            targetId: $target,
            score: 0.25,
            userId: $user->getId(),
            name: 'collaborative',
        )));

        $response = $this->authenticatedRequest('POST', '/api/recommendations/', $user, [
            'source_type' => 'song',
            'source_id' => $sourcePublic,
            'target_type' => 'song',
            'target_id' => $targetPublic,
            'score' => 0.5,
            'name' => 'collaborative',
        ]);

        $error = $this->assertJsonResponse($response, 409, 'error')['error'];
        self::assertSame('recommendation_exists', $error['details']['reason'] ?? null);
        self::assertSame([2, 0], [$this->memberRows($user), $this->memberRows($user, $target)]);
    }

    public function testTheThousandAndFirstApiRowIsRefusedAndTheGeneratorStillWritesTheUsersRows(): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [$target, $targetPublic] = $this->song($user);
        $this->storeMemberRows($user, $source, 999, $target);
        $payload = ['source_type' => 'song', 'source_id' => $sourcePublic, 'target_type' => 'song', 'target_id' => $targetPublic, 'score' => 0.5];

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $payload), 201);
        $overTheCap = array_replace($payload, ['name' => 'over the cap']);
        foreach (['new key' => $overTheCap, 'stored key' => $payload] as $case => $refused) {
            $error = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $refused), 409, 'error')['error'];
            self::assertSame(['reason' => 'recommendation_limit', 'limit' => 1000], $error['details'] ?? null, $case);
        }

        self::assertSame(1000, $this->storedRows($user));

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new SaveRecommendationCommand(
            sourceType: RecommendationType::song(),
            sourceId: $source,
            targetType: RecommendationType::song(),
            targetId: $target,
            score: 0.25,
            userId: $user->getId(),
            name: 'collaborative',
        ));

        self::assertSame(1001, $this->storedRows($user));
        $stillOverTheCap = array_replace($payload, ['name' => 'still over the cap']);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $stillOverTheCap), 409);
    }

    public function testRowsOfItemsThatAreGoneMakeRoomAtTheLimit(): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [$target, $targetPublic] = $this->song($user);
        $this->storeMemberRows($user, $source, 998, $target);
        $this->storeMemberRows($user, $source, 2, null);
        $payload = ['source_type' => 'song', 'source_id' => $sourcePublic, 'target_type' => 'song', 'target_id' => $targetPublic, 'score' => 0.5];

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/recommendations/', $user, $payload), 201);

        self::assertSame([999, 999], [$this->memberRows($user), $this->memberRows($user, $target)]);
    }

    public function testAnItemThatIsDeletedAfterItWasLookedUpIsNotFoundAndNothingIsStored(): void
    {
        $user = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($user);
        [$target, $targetPublic] = $this->song($user);
        // The target goes between the request's lookup and the handler's transaction.
        $lookup = $this->createStub(RecommendationPublicIdentityInterface::class);
        $lookup->method('internalEntityId')->willReturnCallback(function (string $type, string $publicId) use ($source, $target, $targetPublic): Uuid {
            if ($publicId !== $targetPublic) {
                return Uuid::fromString($source);
            }
            $this->entityManager->getConnection()->executeStatement('DELETE FROM songs WHERE id = ?', [$target]);

            return Uuid::fromString($target);
        });
        static::getContainer()->set(RecommendationPublicIdentityInterface::class, $lookup);

        $response = $this->authenticatedRequest('POST', '/api/recommendations/', $user, [
            'source_type' => 'song', 'source_id' => $sourcePublic, 'target_type' => 'song', 'target_id' => $targetPublic, 'score' => 0.5,
        ]);

        $this->assertJsonResponse($response, 404, 'error');
        self::assertSame(0, $this->storedRows($user));
    }

    public function testAnotherMembersRowsDoNotCrowdTheViewersListings(): void
    {
        $crowder = $this->createTestUser();
        $viewer = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($viewer);
        [$target, $targetPublic] = $this->song($viewer);
        $crowding = [];
        for ($i = 0; $i < 100; $i++) {
            $crowding[] = Recommendation::create('song', $source, 'song', Uuid::v7()->toString(), 1.0, $crowder->getId());
            $crowding[] = Recommendation::create('song', Uuid::v7()->toString(), 'song', $target, 1.0, $crowder->getId());
        }
        $this->recommendations->saveMany($crowding);
        $own = Recommendation::create('song', $source, 'song', $target, 0.1, $viewer->getId());
        $this->recommendations->save($own);

        foreach (['/api/recommendations/source/song/' . $sourcePublic, '/api/recommendations/targeting/song/' . $targetPublic] as $path) {
            $data = $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $viewer), 200, 'data')['data'];
            self::assertSame([$own->getPublicId()->toString()], array_column($data, 'public_id'), $path);
        }
    }

    public function testMembersSeeTheirOwnAndGlobalRowsAndAnAdministratorSeesEveryRow(): void
    {
        $owner = $this->createTestUser();
        $member = $this->createTestUser();
        $other = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($owner);
        [$target] = $this->song($owner);
        [$secondTarget] = $this->song($owner);
        $this->grantLibraryOf($source, $member);
        $this->grantLibraryOf($target, $member);
        $global = Recommendation::create('song', $source, 'song', $target, 0.5);
        $owned = Recommendation::create('song', $source, 'song', $target, 0.9, $owner->getId());
        $foreign = Recommendation::create('song', $source, 'song', $secondTarget, 0.7, $other->getId());
        $this->recommendations->saveMany([$global, $owned, $foreign]);

        foreach ([
            'owner' => [$owner, [$owned, $global]],
            'member with access to the library' => [$member, [$global]],
            'administrator' => [$this->createAdminUser(), [$owned, $foreign, $global]],
        ] as $case => [$viewer, $expected]) {
            $data = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/recommendations/source/song/' . $sourcePublic, $viewer), 200, 'data')['data'];
            self::assertSame(
                array_map(static fn (Recommendation $row): string => $row->getPublicId()->toString(), $expected),
                array_column($data, 'public_id'),
                $case,
            );
        }
    }

    public function testInternalAndHiddenEntityAddressesCannotBeResolved(): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        [$internal, $public] = $this->song($owner);
        foreach ([$internal, $public] as $address) {
            $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/recommendations/source/song/' . $address, $other), 404);
        }
        $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/recommendations/source/song/' . $internal, $owner), 404);
        $rec = Recommendation::create('song', $internal, 'song', $internal, 0.5, $other->getId());
        $this->recommendations->save($rec);
        self::assertSame([], $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/recommendations/', $other), 200, 'data')['data']);
    }

    public function testDeletionUsesPublicRecommendationIdentityAndOwnership(): void
    {
        $owner = $this->createTestUser();
        [$source] = $this->song($owner);
        $rec = Recommendation::create('song', $source, 'song', $source, 0.5, $owner->getId());
        $this->recommendations->save($rec);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/recommendations/' . $rec->getId()->toString(), $owner), 404);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/recommendations/' . $rec->getPublicId()->toString(), $this->createTestUser()), 404);
        self::assertNotNull($this->recommendations->findByUuid($rec->getId()));
        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/recommendations/' . $rec->getPublicId()->toString(), $owner)->getStatusCode());
        self::assertNull($this->recommendations->findByUuid($rec->getId()));
    }

    public function testSharedLibraryDoesNotExposeOrDeleteAnotherUsersRecommendation(): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        [$source, $public] = $this->song($owner);
        $db = $this->entityManager->getConnection();
        $library = $db->fetchOne('SELECT album.library_id FROM songs song JOIN albums album ON album.id = song.album_id WHERE song.id = ?', [$source]);
        $db->insert('user_library_access', ['user_id' => $other->getId()->toString(), 'library_id' => $library, 'granted_at' => new \DateTimeImmutable()->format('Y-m-d H:i:s.uP')]);
        $rec = Recommendation::create('song', $source, 'song', $source, 0.5, $owner->getId(), origin: RecommendationOrigin::Member);
        $this->recommendations->save($rec);
        self::assertSame([], $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/recommendations/source/song/' . $public, $other), 200, 'data')['data']);
        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/recommendations/source/song/' . $public, $other)->getStatusCode());
        self::assertNotNull($this->recommendations->findByUuid($rec->getId()));
        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/recommendations/source/song/' . $public, $owner)->getStatusCode());
        $this->entityManager->clear();
        self::assertNull($this->recommendations->findByUuid($rec->getId()));
    }

    public function testAMemberDeletingBySourceRemovesOnlyTheRowsTheyWrote(): void
    {
        $owner = $this->createTestUser();
        [$source, $sourcePublic] = $this->song($owner);
        [$target] = $this->song($owner);
        $written = Recommendation::create('song', $source, 'song', $target, 0.5, $owner->getId(), origin: RecommendationOrigin::Member);
        $generatedForOwner = Recommendation::create('song', $source, 'song', $target, 0.5, $owner->getId(), 'collaborative');
        $generated = Recommendation::create('song', $source, 'song', $target, 0.5, name: 'content');
        $this->recommendations->saveMany([$written, $generatedForOwner, $generated]);

        $response = $this->authenticatedRequest('DELETE', '/api/recommendations/source/song/' . $sourcePublic, $owner);

        self::assertSame(204, $response->getStatusCode());
        $this->entityManager->clear();
        self::assertNull($this->recommendations->findByUuid($written->getId()));
        self::assertNotNull($this->recommendations->findByUuid($generatedForOwner->getId()));
        self::assertNotNull($this->recommendations->findByUuid($generated->getId()));
    }

    public function testAGenerationRunKeepsTheRowsMembersWrote(): void
    {
        $user = $this->createTestUser();
        [$source] = $this->song($user);
        [$target] = $this->song($user);
        $this->sameGenre($source, $target);
        $written = Recommendation::create('song', $source, 'song', $target, 0.5, $user->getId(), origin: RecommendationOrigin::Member);
        $this->recommendations->save($written);

        $result = $this->generate(new GenerateRecommendationsCommand(foreground: true));

        self::assertSame('completed', $result->status);
        $this->entityManager->clear();
        self::assertNotNull($this->recommendations->findByUuid($written->getId()));
        self::assertSame([$target], $this->targetsOf($source, null, 'genre'));
    }

    public function testARunForAUserCompletesAndKeepsTheUsersOwnRowUnderAGeneratedName(): void
    {
        $user = $this->createTestUser();
        [$source] = $this->song($user);
        [$target] = $this->song($user);
        $this->played($user, $source, 3);
        $this->played($user, $target, 2);
        $written = Recommendation::create(
            'song',
            $source,
            'song',
            $target,
            0.5,
            $user->getId(),
            'collaborative',
            origin: RecommendationOrigin::Member,
        );
        $this->recommendations->save($written);

        $result = $this->generate(new GenerateRecommendationsCommand(userId: $user->getId(), foreground: true));

        self::assertSame('completed', $result->status);
        $this->entityManager->clear();
        self::assertSame(RecommendationOrigin::Member, $this->recommendations->findByUuid($written->getId())?->getOrigin());
        // The run still writes the user's collaborative row from the other song.
        self::assertContains($source, $this->targetsOf($target, $user->getId(), 'collaborative'));
    }

    public function testARunForAUserKeepsTheCollaborativeRowsEveryMemberReads(): void
    {
        $user = $this->createTestUser();
        [$source] = $this->song($user);
        [$target] = $this->song($user);
        $shared = Recommendation::create('song', $source, 'song', $target, 0.5, name: 'collaborative');
        $this->recommendations->save($shared);

        $result = $this->generate(new GenerateRecommendationsCommand(userId: $user->getId(), foreground: true));

        self::assertSame('completed', $result->status);
        $this->entityManager->clear();
        self::assertNotNull($this->recommendations->findByUuid($shared->getId()));
    }

    public function testAnonymousRequestsRemainRejected(): void
    {
        foreach (['GET', 'POST', 'DELETE'] as $method) {
            $this->assertJsonResponse($this->anonymousRequest($method, '/api/recommendations/' . ($method === 'DELETE' ? new PublicId()->toString() : '')), 401);
        }
    }

    private function postJson(User $user, string $body): Response
    {
        $this->client->request('POST', '/api/recommendations/', [], [], [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => $user->getId()->toString(),
        ], $body);

        return $this->client->getResponse();
    }

    /** Rows the user wrote through the API, each with a name of its own, that recommend the target, or a song each that is gone. */
    private function storeMemberRows(User $user, string $source, int $count, ?string $target): void
    {
        $this->entityManager->getConnection()->executeStatement(<<<'SQL'
            INSERT INTO recommendations (id, public_id, user_id, name, source_type, source_id, target_type, target_id, score, origin, created_at, updated_at)
            SELECT gen_random_uuid(), substr(md5(random()::text), 1, 21), :user, 'row ' || number, 'song', :source, 'song', coalesce(:target, gen_random_uuid()::text), 0.5, 'member', now(), now()
            FROM generate_series(1, :count) number
            SQL, ['user' => $user->getId()->toString(), 'source' => $source, 'count' => $count, 'target' => $target]);
    }

    private function storedRows(User $user): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM recommendations WHERE user_id = ?', [$user->getId()->toString()]);
    }

    /** The user's member rows, or those of them that recommend the target. */
    private function memberRows(User $user, ?string $target = null): int
    {
        $sql = "SELECT count(*) FROM recommendations WHERE user_id = :user AND origin = 'member'";
        $parameters = ['user' => $user->getId()->toString()];
        if ($target !== null) {
            $sql .= ' AND target_id = :target';
            $parameters['target'] = $target;
        }

        return (int) $this->entityManager->getConnection()->fetchOne($sql, $parameters);
    }

    /**
     * Runs the steps just before and just after the member write of the next request's
     * CreateRecommendationHandler, inside its transaction. Call it before the test's first request.
     */
    private function interleaveMemberWrite(?\Closure $before = null, ?\Closure $after = null): void
    {
        $container = static::getContainer();
        $interleaved = new class ($container->get(RecommendationRepositoryInterface::class), $before, $after) implements RecommendationRepositoryInterface {
            public function __construct(
                private readonly RecommendationRepositoryInterface $inner,
                private readonly ?\Closure $before,
                private readonly ?\Closure $after,
            ) {
            }

            public function insertUnlessStored(Recommendation $recommendation): bool
            {
                $this->before?->__invoke();
                $stored = $this->inner->insertUnlessStored($recommendation);
                $this->after?->__invoke();

                return $stored;
            }

            public function save(Recommendation $recommendation): void
            {
                $this->inner->save($recommendation);
            }

            public function saveMany(array $recommendations): void
            {
                $this->inner->saveMany($recommendations);
            }

            public function lockMemberRecommendations(Uuid $userId): void
            {
                $this->inner->lockMemberRecommendations($userId);
            }

            public function holdItems(Recommendation $recommendation): bool
            {
                return $this->inner->holdItems($recommendation);
            }

            public function deleteMemberRowsOfMissingItems(Uuid $userId): int
            {
                return $this->inner->deleteMemberRowsOfMissingItems($userId);
            }

            public function deleteGeneratedOfSongs(array $songs): void
            {
                $this->inner->deleteGeneratedOfSongs($songs);
            }

            public function countWrittenByMember(Uuid $userId): int
            {
                return $this->inner->countWrittenByMember($userId);
            }

            public function findByUuid(Uuid $uuid): ?Recommendation
            {
                return $this->inner->findByUuid($uuid);
            }

            public function findByPublicId(PublicId $publicId): ?Recommendation
            {
                return $this->inner->findByPublicId($publicId);
            }

            public function findBySource(string $sourceType, string $sourceId, ?Uuid $viewerId, string $name = 'default', int $limit = 100): array
            {
                return $this->inner->findBySource($sourceType, $sourceId, $viewerId, $name, $limit);
            }

            public function findTargeting(string $targetType, string $targetId, ?Uuid $viewerId, int $limit = 100): array
            {
                return $this->inner->findTargeting($targetType, $targetId, $viewerId, $limit);
            }

            public function findForUser(Uuid $userId, int $limit = 50, bool $administrator = false): array
            {
                return $this->inner->findForUser($userId, $limit, $administrator);
            }

            public function deleteBySource(string $sourceType, string $sourceId, ?Uuid $actorId = null): void
            {
                $this->inner->deleteBySource($sourceType, $sourceId, $actorId);
            }

            public function deleteGeneratedBySource(string $sourceType, string $sourceId, ?Uuid $userId, array $sharedNames): void
            {
                $this->inner->deleteGeneratedBySource($sourceType, $sourceId, $userId, $sharedNames);
            }

            public function delete(Recommendation $recommendation): void
            {
                $this->inner->delete($recommendation);
            }
        };
        $container->set(CreateRecommendationHandler::class, new CreateRecommendationHandler(
            $interleaved,
            $container->get(TransactionPortInterface::class),
        ));
    }

    private function generate(GenerateRecommendationsCommand $command): RecommendationGenerationResult
    {
        $result = static::getContainer()->get(MessageBusInterface::class)->dispatch($command)->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(RecommendationGenerationResult::class, $result);

        return $result;
    }

    /** @return list<string> */
    private function targetsOf(string $source, ?Uuid $viewer, string $name): array
    {
        return array_map(
            static fn (Recommendation $row): string => $row->getTargetId(),
            $this->recommendations->findBySource('song', $source, $viewer, $name),
        );
    }

    private function sameGenre(string ...$songs): void
    {
        $db = $this->entityManager->getConnection();
        $genre = Uuid::v7()->toString();
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s.uP');
        $db->insert('genres', ['id' => $genre, 'public_id' => new PublicId()->toString(), 'name' => 'Genre ' . $genre, 'slug' => 'genre-' . $genre, 'created_at' => $now, 'updated_at' => $now]);
        foreach ($songs as $song) {
            $db->insert('genre_song', ['id' => Uuid::v7()->toString(), 'genre_id' => $genre, 'song_id' => $song]);
        }
    }

    private function played(User $user, string $song, int $plays, string $when = 'now'): void
    {
        $now = new \DateTimeImmutable($when)->format('Y-m-d H:i:s.uP');
        $this->entityManager->getConnection()->insert('media_activities', [
            'id' => Uuid::v7()->toString(),
            'public_id' => new PublicId()->toString(),
            'user_id' => $user->getId()->toString(),
            'activity_type' => 'play',
            'song_id' => $song,
            'play_count' => $plays,
            'last_played_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function revokeLibraryOf(string $song, User $user): void
    {
        $db = $this->entityManager->getConnection();
        $library = $db->fetchOne('SELECT album.library_id FROM songs song JOIN albums album ON album.id = song.album_id WHERE song.id = ?', [$song]);
        $db->delete('user_library_access', ['user_id' => $user->getId()->toString(), 'library_id' => $library]);
    }

    private function grantLibraryOf(string $song, User $user): void
    {
        $db = $this->entityManager->getConnection();
        $library = $db->fetchOne('SELECT album.library_id FROM songs song JOIN albums album ON album.id = song.album_id WHERE song.id = ?', [$song]);
        $db->insert('user_library_access', ['user_id' => $user->getId()->toString(), 'library_id' => $library, 'granted_at' => new \DateTimeImmutable()->format('Y-m-d H:i:s.uP')]);
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private static function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }

    /** @return array{string, string} Internal and public identities deliberately differ. */
    private function song(User $user): array
    {
        $db = $this->entityManager->getConnection();
        $library = Uuid::v7()->toString();
        $album = Uuid::v7()->toString();
        $song = Uuid::v7()->toString();
        $public = new PublicId()->toString();
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s.uP');
        $db->insert('libraries', ['id' => $library, 'public_id' => new PublicId()->toString(), 'slug' => 'recommendation-' . (random_bytes(6) |> bin2hex(...)), 'name' => 'Recommendation fixture', 'path' => '/tmp/recommendation-' . (random_bytes(6) |> bin2hex(...)), 'type' => 'music', 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $db->insert('user_library_access', ['user_id' => $user->getId()->toString(), 'library_id' => $library, 'granted_at' => $now]);
        $db->insert('albums', ['id' => $album, 'public_id' => new PublicId()->toString(), 'library_id' => $library, 'title' => 'Recommendation album', 'type' => 'studio', 'locked_fields' => '{}', 'merged_from' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        $db->insert('songs', ['id' => $song, 'public_id' => $public, 'album_id' => $album, 'path' => '/tmp/' . $public . '.mp3', 'hash' => hash('xxh3', $song), 'title' => 'Recommendation song', 'size' => 1000, 'mime_type' => 'audio/mpeg', 'created_at' => $now, 'updated_at' => $now]);
        return [$song, $public];
    }
}
