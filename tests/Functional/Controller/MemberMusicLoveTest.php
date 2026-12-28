<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistAlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * A member loves the songs, albums and artists they can see, through one API per kind shaped as
 * the movie one: PUT and DELETE name the item and whether it is a favorite, the state lookup maps
 * up to 100 items the member can see to their state, and the list pages the loved items the member
 * can see, newest love first. Every answer is private and never stored.
 */
final class MemberMusicLoveTest extends TestCase
{
    private const array TABLES = ['songs' => 'song_loves', 'albums' => 'album_loves', 'artists' => 'artist_loves'];

    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        foreach (array_keys(self::TABLES) as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('kinds')]
    public function testARepeatedSetKeepsOneLoveAndAnUnsetAnswersAlikeWhetherOrNotOneExisted(string $kind): void
    {
        $member = $this->createTestUser();
        $item = $this->item($kind, $this->library($member));
        $key = self::noun($kind) . 'PublicId';

        foreach ([1, 2] as $attempt) {
            self::assertSame([$key => $item, 'favorited' => true], $this->change('PUT', $kind, $member, $item), "Set {$attempt}");
        }
        self::assertSame(1, $this->loves($kind, $member));
        self::assertSame([$item => true], $this->state($kind, $member, [$item]));

        foreach ([1, 2] as $attempt) {
            self::assertSame([$key => $item, 'favorited' => false], $this->change('DELETE', $kind, $member, $item), "Unset {$attempt}");
        }
        self::assertSame(0, $this->loves($kind, $member));
        self::assertSame([$item => false], $this->state($kind, $member, [$item]));
    }

    #[DataProvider('kinds')]
    public function testAnItemTheMemberCannotSeeOrThatDoesNotExistAnswersNotFound(string $kind): void
    {
        $member = $this->createTestUser();
        $hidden = $this->item($kind, $this->library());

        foreach (['PUT', 'DELETE'] as $method) {
            foreach (['hidden' => $hidden, 'unknown' => new PublicId()->toString()] as $case => $item) {
                $response = $this->authenticatedRequest($method, "/api/user/{$kind}/loved/{$item}", $member);
                self::assertSame(404, $response->getStatusCode(), "{$method} of the {$case} item");
            }
        }
        self::assertSame(0, $this->loves($kind, $member));
    }

    #[DataProvider('kinds')]
    public function testTheStateLookupMapsEachItemTheMemberCanSeeAndOmitsTheOthers(string $kind): void
    {
        $member = $this->createTestUser();
        $library = $this->library($member);
        $loved = $this->item($kind, $library);
        $other = $this->item($kind, $library);
        $hidden = $this->item($kind, $this->library());
        $this->change('PUT', $kind, $member, $loved);

        $expected = [$loved => true, $other => false];
        $state = $this->state($kind, $member, [$loved, $other, $hidden]);
        ksort($expected);
        ksort($state);
        self::assertSame($expected, $state);

        $parameter = self::noun($kind) . 'Ids';
        $tooMany = array_map(static fn (): string => new PublicId()->toString(), range(1, 101));
        foreach (['101 IDs' => implode(',', $tooMany), 'a malformed ID' => 'not-a-public-id'] as $case => $ids) {
            $response = $this->authenticatedRequest('GET', "/api/user/{$kind}/loved/state?{$parameter}=" . $ids, $member);
            self::assertArrayHasKey($parameter, $this->assertJsonResponse($response, 400, 'error')['error']['details'], $case);
        }
    }

    /**
     * The list counts only what the member can see: an item of a library the member no longer
     * reads leaves the page and the total, and its love stays for when access returns.
     */
    #[DataProvider('kinds')]
    public function testTheListPagesTheLovedItemsTheMemberCanSeeNewestLoveFirst(string $kind): void
    {
        $member = $this->createTestUser();
        $kept = $this->library($member);
        $revoked = $this->library($member);
        $first = $this->item($kind, $kept);
        $second = $this->item($kind, $revoked);
        $third = $this->item($kind, $kept);
        foreach ([$first, $second, $third] as $item) {
            $this->change('PUT', $kind, $member, $item);
        }

        self::assertSame(['items' => [$third, $second], 'total' => 3, 'lastPage' => 2], $this->page($kind, $member, 'page=1&limit=2'));
        self::assertSame(['items' => [$first], 'total' => 3, 'lastPage' => 2], $this->page($kind, $member, 'page=2&limit=2'));

        $this->service(LibraryAccessPortInterface::class)->revoke($member->getId(), $revoked->getId());

        self::assertSame(['items' => [$third, $first], 'total' => 2, 'lastPage' => 1], $this->page($kind, $member, 'page=1&limit=2'));
        self::assertSame(3, $this->loves($kind, $member));
    }

    #[DataProvider('kinds')]
    public function testAnAdministratorLovesAndListsItemsOfEveryLibrary(string $kind): void
    {
        $administrator = $this->createAdminUser();
        $item = $this->item($kind, $this->library());

        $this->change('PUT', $kind, $administrator, $item);

        self::assertSame(['items' => [$item], 'total' => 1, 'lastPage' => 1], $this->page($kind, $administrator, ''));
    }

    public function testEachListAnswersTheResourceOfItsKind(): void
    {
        $member = $this->createTestUser();
        $library = $this->library($member);
        foreach (array_keys(self::TABLES) as $kind) {
            $this->change('PUT', $kind, $member, $this->item($kind, $library));
        }

        $song = $this->listed('songs', $member)[0];
        self::assertSame(['Something', 'Abbey Road'], [$song['title'], $song['albumName']]);
        self::assertArrayNotHasKey('path', $song, 'A member reads a song without its file path.');
        $album = $this->listed('albums', $member)[0];
        self::assertSame(['Abbey Road', null], [$album['title'], $album['coverImage']]);
        self::assertSame(['The Beatles', 'primary'], [$album['artists'][0]['name'], $album['artists'][0]['role']]);
        self::assertSame('The Beatles', $this->entityManager->getRepository(ArtistEntity::class)->findOneBy(['publicId' => PublicId::fromString($album['artists'][0]['publicId'])])?->getName());
        self::assertSame('The Beatles', $this->listed('artists', $member)[0]['name']);
    }

    /** An artist is visible through a credit on an album or a song of a library the member reads. */
    public function testAnArtistIsVisibleThroughACreditOnAnAlbumOrASongTheMemberCanSee(): void
    {
        $member = $this->createTestUser();
        $readable = $this->library($member);
        $unreadable = $this->library();
        $onAlbum = $this->artist(albumIn: $readable);
        $onSong = $this->artist(songIn: $readable);
        $elsewhere = $this->artist(albumIn: $unreadable, songIn: $unreadable);
        $uncredited = $this->artist();

        foreach (['an album' => $onAlbum, 'a song' => $onSong] as $credit => $artist) {
            self::assertSame(200, $this->authenticatedRequest('PUT', '/api/user/artists/loved/' . $artist, $member)->getStatusCode(), "Credited on {$credit}");
        }
        foreach (['credited only in a library the member cannot read' => $elsewhere, 'without a credit' => $uncredited] as $case => $artist) {
            self::assertSame(404, $this->authenticatedRequest('PUT', '/api/user/artists/loved/' . $artist, $member)->getStatusCode(), "An artist {$case}");
        }
    }

    /** Every love route belongs to the library scope, the scope that covered favorites. */
    #[DataProvider('kinds')]
    public function testADelegatedTokenReachesEveryLoveRouteWithTheLibraryScopeOnly(string $kind): void
    {
        $member = $this->createTestUser();
        $item = $this->item($kind, $this->library($member));
        $routes = [
            ['GET', "/api/user/{$kind}/loved"],
            ['GET', "/api/user/{$kind}/loved/state?" . self::noun($kind) . 'Ids=' . $item],
            ['PUT', "/api/user/{$kind}/loved/{$item}"],
            ['DELETE', "/api/user/{$kind}/loved/{$item}"],
        ];

        foreach ($routes as [$method, $path]) {
            self::assertSame(200, $this->delegatedRequest($method, $path, $member, ['library'])->getStatusCode(), "{$method} {$path} with the library scope");
            $refused = $this->delegatedRequest($method, $path, $member, ['playlist']);
            self::assertSame(403, $refused->getStatusCode(), "{$method} {$path} without it");
            self::assertSame('insufficient_scope', json_decode((string) $refused->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
        }
    }

    /** @return array<string, mixed> the answer's data */
    private function change(string $method, string $kind, User $member, string $item): array
    {
        $response = $this->authenticatedRequest($method, "/api/user/{$kind}/loved/{$item}", $member);
        self::assertPrivate($response);

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }

    /**
     * @param list<string> $items
     *
     * @return array<string, bool>
     */
    private function state(string $kind, User $member, array $items): array
    {
        $response = $this->authenticatedRequest('GET', "/api/user/{$kind}/loved/state?" . self::noun($kind) . 'Ids=' . implode(',', $items), $member);
        self::assertPrivate($response);

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }

    /**
     * @return array{items: list<string>, total: int, lastPage: int}
     *
     * @phpstan-impure
     */
    private function page(string $kind, User $member, string $query): array
    {
        $response = $this->authenticatedRequest('GET', "/api/user/{$kind}/loved?{$query}", $member);
        self::assertPrivate($response);
        $body = $this->assertJsonResponse($response, 200, 'meta');

        return ['items' => array_column($body['data'], 'publicId'), 'total' => $body['meta']['total'], 'lastPage' => $body['meta']['last_page']];
    }

    /** @return list<array<string, mixed>> */
    private function listed(string $kind, User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', "/api/user/{$kind}/loved", $member), 200, 'data')['data'];
    }

    /** The number of the member's loves of the kind, whether or not the member can see the items. */
    private function loves(string $kind, User $member): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM ' . self::TABLES[$kind] . ' WHERE user_id = ?',
            [$member->getId()->toString()],
        );
    }

    /** A music library, which $member, when given, can read. */
    private function library(?User $member = null): LibraryEntity
    {
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Music', 'music-' . $suffix, '/media/music-' . $suffix, 'music', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();
        if ($member !== null) {
            $this->service(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());
        }

        return $library;
    }

    /**
     * A new item of the kind in the library, on the album "Abbey Road" by "The Beatles", who are
     * credited on it: the song "Something", the album, or the artist. Returns its public ID.
     */
    private function item(string $kind, LibraryEntity $library): string
    {
        $album = new AlbumEntity(new PublicId(), $library, 'Abbey Road', 'album');
        $song = new SongEntity(new PublicId(), $album, 'Something', '/media/' . (new PublicId()->toString()) . '.flac', 1, 'audio/flac');
        $artist = new ArtistEntity(new PublicId(), 'The Beatles');
        foreach ([$album, $song, $artist, new ArtistAlbumEntity($artist, $album, 'primary', 'The Beatles')] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $item = match ($kind) {
            'songs' => $song,
            'albums' => $album,
            'artists' => $artist,
            default => throw new \InvalidArgumentException('No kind ' . $kind),
        };

        return $item->getPublicId()->toString();
    }

    /** An artist credited on a new album in $albumIn and on a new song in $songIn; returns its public ID. */
    private function artist(?LibraryEntity $albumIn = null, ?LibraryEntity $songIn = null): string
    {
        $artist = new ArtistEntity(new PublicId(), 'Credited artist');
        $this->entityManager->persist($artist);
        if ($albumIn !== null) {
            $album = new AlbumEntity(new PublicId(), $albumIn, 'Credited album', 'album');
            $this->entityManager->persist($album);
            $this->entityManager->persist(new ArtistAlbumEntity($artist, $album, 'primary', 'Credited artist'));
        }
        if ($songIn !== null) {
            $album = new AlbumEntity(new PublicId(), $songIn, 'Compilation', 'compilation');
            $song = new SongEntity(new PublicId(), $album, 'Credited song', '/media/' . (new PublicId()->toString()) . '.flac', 1, 'audio/flac');
            foreach ([$album, $song, new ArtistSongEntity($artist, $song, 'primary', 'Credited artist')] as $entity) {
                $this->entityManager->persist($entity);
            }
        }
        $this->entityManager->flush();

        return $artist->getPublicId()->toString();
    }

    /** The singular of the kind, which names its state lookup's parameter and its answer's key. */
    private static function noun(string $kind): string
    {
        return substr($kind, 0, -1);
    }

    private static function assertPrivate(Response $response): void
    {
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = static::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
