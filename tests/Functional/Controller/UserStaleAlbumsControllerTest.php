<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;

/**
 * The Music home's row of albums the member has not played for a while: albums whose newest
 * play lies more than 90 days back, most played first.
 */
final class UserStaleAlbumsControllerTest extends TestCase
{
    private const ROUTE = '/api/user/albums/not-played';

    public function testRequiresAuthentication(): void
    {
        $this->assertJsonResponse($this->anonymousRequest('GET', self::ROUTE), 401);
    }

    public function testListsAlbumsLastPlayedOverNinetyDaysAgoByTotalPlays(): void
    {
        $user = $this->createTestUser();
        $library = $this->library($user);
        $fewPlays = $this->album($library, 'Few plays');
        $manyPlays = $this->album($library, 'Many plays');
        $recent = $this->album($library, 'Recent');
        $this->play($user, $fewPlays, 5, '120 days');
        $this->play($user, $manyPlays, 30, '120 days');
        $this->play($user, $recent, 50, '10 days');

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROUTE, $user), 200);

        self::assertSame(['Many plays', 'Few plays'], array_column($data['data'], 'albumTitle'));
        self::assertSame([$manyPlays['publicId'], $fewPlays['publicId']], array_column($data['data'], 'albumPublicId'));
        self::assertSame([30, 5], array_column($data['data'], 'playCount'));
        self::assertNull($data['data'][0]['songTitle']);
        self::assertArrayHasKey('lastPlayedAt', $data['data'][0]);
        self::assertArrayHasKey('coverImage', $data['data'][0]);
    }

    public function testAnAlbumCountsAllItsSongsAndItsNewestPlay(): void
    {
        $user = $this->createTestUser();
        $album = $this->album($this->library($user), 'Mixed');
        $this->play($user, $album, 4, '200 days');
        $this->play($user, $album, 3, '100 days');
        $this->play($user, $album, 1, '5 days');

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROUTE, $user), 200);

        self::assertSame([], $data['data'], 'One song played 5 days ago keeps the album out of the row.');
    }

    public function testSumsPlaysOverTheSongsOfAnAlbum(): void
    {
        $user = $this->createTestUser();
        $album = $this->album($this->library($user), 'Summed');
        $this->play($user, $album, 4, '200 days');
        $this->play($user, $album, 3, '100 days');

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROUTE, $user), 200);

        self::assertSame([7], array_column($data['data'], 'playCount'));
    }

    public function testSongRowsWithoutAnAlbumAreIgnored(): void
    {
        $user = $this->createTestUser();
        $album = $this->album($this->library($user), 'Album');
        $this->play($user, $album, 9, '150 days', withAlbumId: false);

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROUTE, $user), 200);

        self::assertSame([], $data['data']);
    }

    public function testAnotherMembersPlaysNeverAppear(): void
    {
        $listener = $this->createTestUser();
        $viewer = $this->createTestUser();
        $library = $this->library($listener);
        $this->grant($viewer, $library);
        $this->play($listener, $this->album($library, 'Theirs'), 12, '120 days');

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROUTE, $viewer), 200);

        self::assertSame([], $data['data']);
    }

    public function testAlbumsOutsideTheMembersLibrariesAreLeftOut(): void
    {
        $user = $this->createTestUser();
        $visible = $this->album($this->library($user), 'Visible');
        $hidden = $this->album($this->library(null), 'Hidden');
        $this->play($user, $visible, 2, '120 days');
        $this->play($user, $hidden, 40, '120 days');

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROUTE, $user), 200);

        self::assertSame(['Visible'], array_column($data['data'], 'albumTitle'));
    }

    public function testReturnsAtMostTwentyAlbums(): void
    {
        $user = $this->createTestUser();
        $library = $this->library($user);
        foreach (range(1, 22) as $plays) {
            $this->play($user, $this->album($library, 'Album ' . $plays), $plays, '120 days');
        }

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROUTE, $user), 200);

        self::assertCount(20, $data['data']);
        self::assertSame(22, $data['data'][0]['playCount']);
    }

    /** The library's ID; a member passed in is granted it. */
    private function library(?User $member): Uuid
    {
        $id = Uuid::v7();
        $suffix = random_bytes(4) |> bin2hex(...);
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO libraries (id, public_id, slug, name, path, type, sort_order, created_at, updated_at) VALUES (?, ?, ?, 'Library', ?, 'music', 0, clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString(), 'music-' . $suffix, '/media/music-' . $suffix],
        );
        if ($member !== null) {
            $this->grant($member, $id);
        }

        return $id;
    }

    private function grant(User $member, Uuid $library): void
    {
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $library);
    }

    /** @return array{id: Uuid, publicId: string} */
    private function album(Uuid $library, string $title): array
    {
        $id = Uuid::v7();
        $publicId = (new PublicId())->toString();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, ?, 'album', clock_timestamp(), clock_timestamp())",
            [$id->toString(), $publicId, $library->toString(), $title],
        );

        return ['id' => $id, 'publicId' => $publicId];
    }

    /**
     * Stores one song of the album with the member's play row; `$ago` is how long before now
     * the song was last played.
     *
     * @param array{id: Uuid, publicId: string} $album
     */
    private function play(User $member, array $album, int $plays, string $ago, bool $withAlbumId = true): void
    {
        $connection = $this->entityManager->getConnection();
        $song = Uuid::v7();
        $connection->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (?, ?, ?, 'Song', ?, 1000000, 'audio/flac', clock_timestamp(), clock_timestamp())",
            [$song->toString(), (new PublicId())->toString(), $album['id']->toString(), '/music/' . $song->toString() . '.flac'],
        );
        $connection->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, album_id, play_count, last_played_at, created_at, updated_at) VALUES (?, ?, ?, 'play', ?, ?, ?, clock_timestamp() - ?::interval, clock_timestamp(), clock_timestamp())",
            [
                Uuid::v7()->toString(),
                (new PublicId())->toString(),
                $member->getId()->toString(),
                $song->toString(),
                $withAlbumId ? $album['id']->toString() : null,
                $plays,
                $ago,
            ],
        );
    }
}
