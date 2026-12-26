<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Activity\DeletedWhilePlayed;
use App\Tests\Functional\TestCase;

final class ActivityControllerTest extends TestCase
{
    public function testPlayRequiresAuth(): void
    {
        $response = $this->anonymousRequest('POST', '/api/activity/play', [
            'songId' => new PublicId()->toString(),
        ]);

        $this->assertJsonResponse($response, 401);
    }

    public function testRecordPlay(): void
    {
        $user = $this->createTestUser();
        $songId = $this->createSongFixture($user);

        $response = $this->authenticatedRequest('POST', '/api/activity/play', $user, [
            'songId' => $songId,
            'platform' => 'web',
            'player' => 'browser',
        ]);

        $data = $this->assertJsonResponse($response, 201, 'data');
        $this->assertSame($songId, $data['data']['songId']);
        $this->assertSame($user->getPublicId()->toString(), $data['data']['userId']);
        $this->assertArrayNotHasKey('uuid', $data['data']);
        $this->assertStringNotContainsString($user->getId()->toString(), (string) $response->getContent());
    }

    public function testAPlayOfASongDeletedWhileItIsStoredAnswersNotFoundAndStoresNothing(): void
    {
        $user = $this->createTestUser();
        $songId = $this->createSongFixture($user);
        $connection = $this->entityManager->getConnection();
        $song = Uuid::fromString((string) $connection->fetchOne('SELECT id FROM songs WHERE public_id = ?', [$songId]));
        DeletedWhilePlayed::arrange($connection, $song, 'songs', $song);

        $response = $this->authenticatedRequest('POST', '/api/activity/play', $user, ['songId' => $songId]);

        $this->assertJsonResponse($response, 404);
        $this->assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM media_activities WHERE user_id = ?', [$user->getId()->toString()]));
    }

    public function testAPlayOfAMemberWhoseAccountIsDeletedWhileItIsStoredAnswersUnauthorized(): void
    {
        $user = $this->createTestUser();
        $songId = $this->createSongFixture($user);
        $connection = $this->entityManager->getConnection();
        $song = Uuid::fromString((string) $connection->fetchOne('SELECT id FROM songs WHERE public_id = ?', [$songId]));
        DeletedWhilePlayed::arrange($connection, $song, 'users', $user->getId());

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $user, ['songId' => $songId]), 401);
    }

    public function testAPlatformOrPlayerOver64CharactersIsRefusedAndNoPlayIsRecorded(): void
    {
        $user = $this->createTestUser();
        $songId = $this->createSongFixture($user);

        $response = $this->authenticatedRequest('POST', '/api/activity/play', $user, [
            'songId' => $songId,
            'platform' => str_repeat('p', 65),
            'player' => str_repeat('p', 65),
        ]);

        $error = $this->assertJsonResponse($response, 422, 'error');
        $this->assertSame(['platform', 'player'], array_keys($error['error']['details']));
        $this->assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM media_activities WHERE user_id = ?',
            [$user->getId()->toString()],
        ));
    }

    public function testHistoryReturnsEmptyList(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('GET', '/api/activity/history', $user);

        $data = $this->assertJsonResponse($response, 200, 'data');
        $this->assertIsArray($data['data']);
    }

    /** Love moved to the per-type love endpoints; the play-history toggle and list are gone. */
    public function testTheRetiredLoveRoutesDoNotRoute(): void
    {
        $user = $this->createTestUser();
        $songId = $this->createSongFixture($user);
        $play = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $user, ['songId' => $songId]), 201, 'data');

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/love/' . $play['data']['publicId'], $user), 404);
        $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/activity/loved', $user), 404);
    }

    /** A history row reports whether the member loves its song, which the love store holds. */
    public function testAHistoryRowReportsTheLoveOfItsSong(): void
    {
        $user = $this->createTestUser();
        $songPublicId = $this->createSongFixture($user);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $user, ['songId' => $songPublicId]), 201);
        $song = Uuid::fromString((string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM songs WHERE public_id = ?', [$songPublicId]));
        $loves = static::getContainer()->get(LovePortInterface::class);

        $loves->set($user->getId(), LoveKind::Song, $song);
        self::assertSame([true], $this->lovedFlags($user));

        $loves->unset($user->getId(), LoveKind::Song, $song);
        self::assertSame([false], $this->lovedFlags($user));
    }

    public function testInternalMediaUuidCannotRecordActivity(): void
    {
        $user = $this->createTestUser();
        $publicId = $this->createSongFixture($user);
        $internalId = $this->entityManager->getConnection()->fetchOne('SELECT id FROM songs WHERE public_id = :publicId', ['publicId' => $publicId]);

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $user, ['songId' => $internalId]), 400);
    }

    public function testPublicMediaOutsideTheUsersLibraryScopeCannotRecordActivity(): void
    {
        $owner = $this->createTestUser();
        $intruder = $this->createTestUser();
        $publicId = $this->createSongFixture($owner);

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $intruder, ['songId' => $publicId]), 404);
    }

    /** @return list<bool> the love flag of each of the user's history rows */
    private function lovedFlags(User $user): array
    {
        return array_column($this->assertJsonResponse($this->authenticatedRequest('GET', '/api/activity/history', $user), 200, 'data')['data'], 'love');
    }

    /**
     * Create a library -> album -> song chain and return the song's public ID,
     * which the /play endpoint resolves within the user's library scope.
     */
    private function createSongFixture(User $user): string
    {
        $libraryId = Uuid::v7();
        $albumId = Uuid::v7();
        $songId = Uuid::v7();
        $songPublicId = new PublicId();
        $now = new \DateTimeImmutable();
        $conn = $this->entityManager->getConnection();

        $conn->executeStatement(
            'INSERT INTO libraries (id, public_id, slug, name, path, type, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$libraryId->toString(), new PublicId()->toString(), 'lib-' . (random_bytes(4) |> bin2hex(...)), 'Test Library', '/tmp/test-' . (random_bytes(4) |> bin2hex(...)), 'music', 0, $now->format('Y-m-d H:i:s.uP'), $now->format('Y-m-d H:i:s.uP')],
        );
        $conn->executeStatement(
            'INSERT INTO albums (id, public_id, library_id, title, type, year, locked_fields, merged_from, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$albumId->toString(), new PublicId()->toString(), $libraryId->toString(), 'Album', 'studio', 2023, '{}', '[]', $now->format('Y-m-d H:i:s.uP'), $now->format('Y-m-d H:i:s.uP')],
        );
        $conn->executeStatement(
            'INSERT INTO songs (id, public_id, album_id, path, hash, title, size, mime_type, length, track, disc, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$songId->toString(), $songPublicId->toString(), $albumId->toString(), 'track.mp3', 'hash1', 'Track', 1000, 'audio/mpeg', 180.0, 1, 1, $now->format('Y-m-d H:i:s.uP'), $now->format('Y-m-d H:i:s.uP')],
        );

        static::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $libraryId);

        return $songPublicId->toString();
    }
}
