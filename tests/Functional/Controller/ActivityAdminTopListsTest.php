<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Doctrine\DBAL\Types\Types;

/** A play names only its song; the statistics take the artists and the album from that song. */
final class ActivityAdminTopListsTest extends TestCase
{
    private AlbumEntity $album;

    protected function setUp(): void
    {
        parent::setUp();
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Plays', 'plays-' . $suffix, '/media/plays-' . $suffix, 'music', 'local');
        $this->album = new AlbumEntity(new PublicId(), $library, 'The Album', 'album');
        $this->entityManager->persist($library);
        $this->entityManager->persist($this->album);

        $ada = $this->artist('Ada');
        $ben = $this->artist('Ben');
        $guest = $this->artist('Guest');
        $solo = $this->song('Solo', [[$ada, 'primary'], [$guest, 'featured']]);
        $duet = $this->song('Duet', [[$ben, 'primary'], [$ada, 'primary']]);
        $uncredited = $this->song('Uncredited', []);
        $this->entityManager->flush();

        $first = $this->createTestUser();
        $this->play($first, $solo, 3);
        $this->play($first, $duet, 5);
        $this->play($this->createTestUser(), $solo, 4);
        $this->play($first, $uncredited, 1);
    }

    public function testTopTracksNameTheArtistsAndAlbumOfTheSong(): void
    {
        self::assertSame([
            ['track_name' => 'Solo', 'artist_name' => 'Ada', 'album_name' => 'The Album', 'play_count' => 7],
            ['track_name' => 'Duet', 'artist_name' => 'Ada, Ben', 'album_name' => 'The Album', 'play_count' => 5],
            ['track_name' => 'Uncredited', 'artist_name' => null, 'album_name' => 'The Album', 'play_count' => 1],
        ], $this->read('top-tracks'));
    }

    public function testTopArtistsCountThePlaysOfEveryPrimaryArtist(): void
    {
        self::assertSame([
            ['artist_name' => 'Ada', 'play_count' => 12],
            ['artist_name' => 'Ben', 'play_count' => 5],
        ], $this->read('top-artists'));
    }

    public function testTheSummaryCountsArtistsOnceAndPlaysOnce(): void
    {
        $summary = $this->read('summary');

        self::assertSame(2, $summary['unique_artists']);
        self::assertSame(3, $summary['unique_tracks']);
        self::assertSame(13, $summary['total_plays']);
    }

    private function artist(string $name): ArtistEntity
    {
        $artist = new ArtistEntity(new PublicId(), $name);
        $this->entityManager->persist($artist);

        return $artist;
    }

    /** @param list<array{ArtistEntity, string}> $credits */
    private function song(string $title, array $credits): SongEntity
    {
        $song = new SongEntity(new PublicId(), $this->album, $title, '/media/' . $title . '.flac', 1_000, 'audio/flac');
        $this->entityManager->persist($song);
        foreach ($credits as [$artist, $role]) {
            $this->entityManager->persist(new ArtistSongEntity($artist, $song, $role, $artist->getName()));
        }

        return $song;
    }

    private function play(User $listener, SongEntity $song, int $times): void
    {
        $at = new \DateTimeImmutable('2026-03-10 12:00:00', new \DateTimeZone('UTC'));
        $this->entityManager->getConnection()->insert('media_activities', [
            'id' => (new Uuid())->toString(),
            'public_id' => (new PublicId())->toString(),
            'user_id' => $listener->getId()->toString(),
            'activity_type' => 'play',
            'song_id' => $song->getId()->toString(),
            'play_count' => $times,
            'last_played_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ], array_fill_keys(['last_played_at', 'created_at', 'updated_at'], Types::DATETIME_IMMUTABLE));
    }

    /** @return array<array-key, mixed> */
    private function read(string $list): array
    {
        $response = $this->authenticatedRequest(
            'GET',
            '/api/admin/activity/' . $list . '?from=2026-03-10&to=2026-03-10',
            $this->createAdminUser(),
        );

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }
}
