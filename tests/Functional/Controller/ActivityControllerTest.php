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
use PHPUnit\Framework\Attributes\TestWith;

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

    public function testAPlayThatIsReportedLaterCountsOnceAtTheTimeItHappened(): void
    {
        $user = $this->createTestUser();
        $play = [
            'songId' => $this->createSongFixture($user),
            'playId' => '0197a1c2-8d3e-4f5a-9b6c-7d8e9f0a1b2c',
            'playedAt' => '2026-12-24T20:15:30.250+01:00',
        ];
        $record = fn (array $report): array => $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $user, $report), 201, 'data')['data'];

        self::assertSame(1, $record($play)['playCount']);
        $again = $record($play);
        self::assertSame(1, $again['playCount']);
        self::assertSame('2026-12-24T19:15:30+00:00', $again['lastPlayedAt']);

        self::assertSame(2, $record(['playId' => '0197a1c2-8d3e-4f5a-9b6c-7d8e9f0a1b2d'] + $play)['playCount']);
    }

    /** @param array<string, string> $report */
    #[TestWith([['playId' => 'song-1']], 'an id of another form')]
    #[TestWith([['playedAt' => '2026-12-24T20:15:30']], 'a time without a timezone')]
    #[TestWith([['playedAt' => 'yesterday']], 'no time')]
    public function testAPlayWhoseIdOrTimeCannotBeReadIsNotRecorded(array $report): void
    {
        $user = $this->createTestUser();
        $songId = $this->createSongFixture($user);

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $user, ['songId' => $songId] + $report), 422);
        self::assertSame([], $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/activity/history', $user), 200, 'data')['data']);
    }

    public function testAPlayKeptFromBeforeAnAlbumMergeCountsOnTheAlbumThatHasTheSongNow(): void
    {
        $user = $this->createTestUser();
        $songId = $this->createSongFixture($user);
        $connection = $this->entityManager->getConnection();
        $merged = (string) $connection->fetchOne('SELECT album.public_id FROM albums album JOIN songs song ON song.album_id = album.id WHERE song.public_id = ?', [$songId]);
        $kept = new PublicId()->toString();
        $connection->executeStatement(
            'INSERT INTO albums (id, public_id, library_id, title, type, year, locked_fields, merged_from, created_at, updated_at)
             SELECT ?, ?, library_id, \'Kept album\', type, year, locked_fields, merged_from, created_at, updated_at FROM albums WHERE public_id = ?',
            [Uuid::v7()->toString(), $kept, $merged],
        );
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/albums/merge', $this->createAdminUser(), ['targetPublicId' => $kept, 'sourcePublicId' => $merged]), 200);

        $play = $this->authenticatedRequest('POST', '/api/activity/play', $user, ['songId' => $songId, 'albumId' => $merged, 'playedAt' => '2026-12-24T20:15:30+01:00']);

        $stored = $this->assertJsonResponse($play, 201, 'data')['data'];
        self::assertSame([$songId, $kept, 1], [$stored['songId'], $stored['albumId'], $stored['playCount']]);
    }

    public function testAPlayWhoseArtistIsGoneCountsWithoutAnArtist(): void
    {
        $user = $this->createTestUser();
        $play = ['songId' => $this->createSongFixture($user), 'artistId' => new PublicId()->toString()];

        $stored = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/play', $user, $play), 201, 'data')['data'];

        self::assertSame([$play['songId'], null, 1], [$stored['songId'], $stored['artistId'], $stored['playCount']]);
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
