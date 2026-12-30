<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog\Interface\Controller;

use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AlbumControllerTest extends TestCase
{
    /** No album has a malformed public ID, so a lookup by one answers as an unknown ID does. */
    #[DataProvider('albumLookups')]
    public function testAMalformedAlbumIdIsNotFoundLikeAnUnknownOne(string $suffix): void
    {
        $user = $this->createTestUser();

        $malformed = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/albums/not-an-id' . $suffix, $user), 404, 'error');
        $unknown = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/albums/' . new PublicId() . $suffix, $user), 404, 'error');

        self::assertSame($unknown, $malformed);
    }

    /** @return iterable<string, array{string}> */
    public static function albumLookups(): iterable
    {
        yield 'album' => [''];
        yield 'cover' => ['/cover'];
        yield 'duplicates' => ['/duplicates'];
    }

    public function testAnAlbumListsItsSongsByDiscAndTrack(): void
    {
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Order Library', 'order-library-' . $suffix, '/media/order-library-' . $suffix, 'music', 'local');
        $album = new AlbumEntity(new PublicId(), $library, 'Order Album', 'album');
        $this->entityManager->persist($library);
        $this->entityManager->persist($album);
        foreach ([[2, 1], [1, 10], [1, null], [1, 2], [2, null], [1, 1]] as [$disc, $track]) {
            $title = $disc . '-' . ($track ?? 'none');
            $song = new SongEntity(new PublicId(), $album, $title, $library->getPath() . '/' . $title . '.flac', 1_000, 'audio/flac');
            $song->setDisc($disc);
            $song->setTrack($track);
            $this->entityManager->persist($song);
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $response = $this->authenticatedRequest('GET', '/api/albums/' . $album->getPublicId(), $this->createAdminUser());

        $songs = $this->assertJsonResponse($response, 200, 'data')['data']['songs'];
        self::assertSame(['1-1', '1-2', '1-10', '1-none', '2-1', '2-none'], array_column($songs, 'title'));
    }

    public function testTheSongsOfACompilationNameTheirOwnArtistsAndTheirAlbum(): void
    {
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Compilation Library', 'compilation-' . $suffix, '/media/compilation-' . $suffix, 'music', 'local');
        $album = new AlbumEntity(new PublicId(), $library, 'Harbour Nights', 'compilation');
        $album->setLanguage('dan');
        $this->entityManager->persist($library);
        $this->entityManager->persist($album);
        foreach (['Mira Solberg', 'Lantern Quay', null] as $index => $artistName) {
            $song = new SongEntity(new PublicId(), $album, 'Song ' . $index, $library->getPath() . '/' . $index . '.flac', 1_000, 'audio/flac');
            $song->setTrack($index + 1);
            $this->entityManager->persist($song);
            if ($artistName !== null) {
                $artist = new ArtistEntity(new PublicId(), $artistName);
                $this->entityManager->persist($artist);
                $this->entityManager->persist(new ArtistSongEntity($artist, $song, 'primary', $artistName));
            }
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $response = $this->authenticatedRequest('GET', '/api/albums/' . $album->getPublicId(), $this->createAdminUser());

        $songs = $this->assertJsonResponse($response, 200, 'data')['data']['songs'];
        self::assertSame(['Mira Solberg', 'Lantern Quay', null], array_column($songs, 'artistName'));
        self::assertSame(['Harbour Nights'], array_column($songs, 'albumName') |> array_unique(...));
        self::assertSame(['dan'], array_column($songs, 'albumLanguage') |> array_unique(...));
    }
}
