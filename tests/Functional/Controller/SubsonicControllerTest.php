<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Application\Port\SubsonicCredentialAdministrationInterface;
use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistAlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\GenreEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\GenreSongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Lyrics\Domain\Model\Lyrics;
use App\Lyrics\Domain\Repository\LyricsRepositoryInterface;
use App\Playlist\Domain\Model\Playlist;
use App\Playlist\Domain\Repository\PlaylistRepositoryInterface;
use App\Recommendation\Infrastructure\Doctrine\Entity\RecommendationEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Activity\DeletedWhilePlayed;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Subsonic-compatible API as its clients meet it: the member reads "Abbey Road" and "Let It Be"
 * by The Beatles and "Arrival" by ABBA, and a library with "Revolver" is not theirs.
 */
final class SubsonicControllerTest extends TestCase
{
    private const string PASSWORD = 'password123';

    private User $member;

    /** @var array<string, string> the public IDs of the albums, artists and songs by their names */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser('listener@baander.app', password: self::PASSWORD);
        $music = $this->library($this->member);
        $beatles = $this->newArtist('The Beatles');
        $abba = $this->newArtist('ABBA');
        $this->newAlbum($music, $beatles, 'Abbey Road', 1969, [
            ['Something', 2, 'Rock', 182.6, 'mp3', 320_000],
            ['Come Together', 1, 'Blues', 259.6, 'flac', 900_000],
        ]);
        $this->newAlbum($music, $beatles, 'Let It Be', 1970, [['Get Back', 1, 'Rock', 189.0, 'mp3', 128_000]]);
        $this->newAlbum($music, $abba, 'Arrival', 1976, [['Dancing Queen', 1, 'Pop', 230.0, 'mp3', 192_000]]);
        $this->newAlbum($this->library(), $beatles, 'Revolver', 1966, [['Taxman', 1, 'Rock', 159.0, 'mp3', 320_000]]);
    }

    public function testAnAnswerIsXmlUnlessTheClientAsksForJson(): void
    {
        $xml = $this->call('getAlbum', ['id' => $this->ids['Abbey Road']], format: null);

        self::assertSame('text/xml; charset=utf-8', $xml->headers->get('Content-Type'));
        $album = new \SimpleXMLElement((string) $xml->getContent())->album;
        self::assertSame('Abbey Road', (string) $album['name']);
        self::assertSame('2', (string) $album['songCount']);
        self::assertSame(['Come Together', 'Something'], [(string) $album->song[0]['title'], (string) $album->song[1]['title']]);

        self::assertSame('Abbey Road', $this->answer('getAlbum.view', ['id' => $this->ids['Abbey Road']])['album']['name']);
    }

    public function testAnAlbumAndItsSongsCarryWhatTheProtocolRequires(): void
    {
        $album = $this->answer('getAlbum', ['id' => $this->ids['Abbey Road']])['album'];

        self::assertSame(
            ['The Beatles', $this->ids['The Beatles'], 2, 442, 1969, 0, 'Blues', [['name' => 'Blues'], ['name' => 'Rock']]],
            [
                $album['artist'], $album['artistId'], $album['songCount'], $album['duration'], $album['year'], $album['playCount'],
                $album['genre'], $album['genres'],
            ],
        );
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z\z/', $album['created']);
        self::assertArrayNotHasKey('starred', $album);
        self::assertArrayNotHasKey('coverArt', $album, 'An album without a cover offers none.');
        $song = $album['song'][1];
        $expected = [
            'id' => $this->ids['Something'], 'parent' => $this->ids['Abbey Road'], 'isDir' => false, 'title' => 'Something',
            'album' => 'Abbey Road', 'artist' => 'The Beatles', 'track' => 2, 'year' => 1969, 'genre' => 'Rock',
            'suffix' => 'mp3', 'duration' => 183, 'bitRate' => 320, 'albumId' => $this->ids['Abbey Road'],
            'artistId' => $this->ids['The Beatles'], 'type' => 'music',
        ];
        self::assertSame($expected, array_intersect_key($song, $expected));
    }

    /** @return iterable<string, array{array<string, int|string>, list<string>}> */
    public static function albumLists(): iterable
    {
        yield 'by name' => [['type' => 'alphabeticalByName'], ['Abbey Road', 'Arrival', 'Let It Be']];
        yield 'by artist' => [['type' => 'alphabeticalByArtist'], ['Arrival', 'Abbey Road', 'Let It Be']];
        yield 'newest' => [['type' => 'newest'], ['Arrival', 'Let It Be', 'Abbey Road']];
        yield 'the second page' => [['type' => 'newest', 'size' => 2, 'offset' => 2], ['Abbey Road']];
        yield 'by year' => [['type' => 'byYear', 'fromYear' => 1969, 'toYear' => 1970], ['Abbey Road', 'Let It Be']];
        yield 'by year, the latest first' => [['type' => 'byYear', 'fromYear' => 1980, 'toYear' => 1970], ['Arrival', 'Let It Be']];
        yield 'by genre, as a genre is named' => [['type' => 'byGenre', 'genre' => 'rock'], ['Abbey Road', 'Let It Be']];
        yield 'never played' => [['type' => 'frequent'], []];
        yield 'never starred' => [['type' => 'starred'], []];
        yield 'never rated' => [['type' => 'highest'], []];
    }

    /**
     * @param array<string, int|string> $parameters
     * @param list<string>              $titles
     */
    #[DataProvider('albumLists')]
    public function testAnAlbumListHoldsTheAlbumsOfItsType(array $parameters, array $titles): void
    {
        self::assertSame($titles, array_column($this->answer('getAlbumList2', $parameters)['albumList2']['album'], 'name'));
        $folders = $this->answer('getAlbumList', $parameters)['albumList']['album'];
        self::assertSame($titles, array_column($folders, 'title'));
        self::assertSame(array_fill(0, count($titles), true), array_column($folders, 'isDir'));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function incompleteRequests(): iterable
    {
        yield 'a list by year without the years' => ['getAlbumList2', ['type' => 'byYear', 'fromYear' => '1969']];
        yield 'a list by genre without the genre' => ['getAlbumList2', ['type' => 'byGenre']];
        yield 'an unknown list' => ['getAlbumList2', ['type' => 'loudest']];
        yield 'a size that is not a number' => ['getAlbumList2', ['type' => 'newest', 'size' => 'many']];
        yield 'a rating without an item' => ['setRating', ['rating' => '3']];
    }

    /** @param array<string, string> $parameters */
    #[DataProvider('incompleteRequests')]
    public function testAnIncompleteOrMalformedRequestIsRefused(string $method, array $parameters): void
    {
        self::assertSame(10, $this->failure($method, $parameters));
    }

    public function testRandomListsDrawFromTheWholeSelection(): void
    {
        $albums = array_column($this->answer('getAlbumList2', ['type' => 'random'])['albumList2']['album'], 'name');
        sort($albums);
        self::assertSame(['Abbey Road', 'Arrival', 'Let It Be'], $albums);
        self::assertCount(1, $this->answer('getAlbumList2', ['type' => 'random', 'size' => 2, 'offset' => 2])['albumList2']['album']);
        self::assertSame([], $this->answer('getAlbumList2', ['type' => 'random', 'offset' => 3])['albumList2']['album']);

        $rock = array_column($this->answer('getRandomSongs', ['genre' => 'Rock'])['randomSongs']['song'], 'title');
        sort($rock);
        self::assertSame(['Get Back', 'Something'], $rock);
        $seventies = $this->answer('getRandomSongs', ['fromYear' => 1971, 'toYear' => 1979])['randomSongs']['song'];
        self::assertSame(['Dancing Queen'], array_column($seventies, 'title'));
        self::assertCount(1, $this->answer('getRandomSongs', ['size' => 1])['randomSongs']['song']);
    }

    public function testGenresAreCountedAndTheirSongsListed(): void
    {
        self::assertSame(
            [
                ['value' => 'Blues', 'songCount' => 1, 'albumCount' => 1],
                ['value' => 'Pop', 'songCount' => 1, 'albumCount' => 1],
                ['value' => 'Rock', 'songCount' => 2, 'albumCount' => 2],
            ],
            $this->answer('getGenres')['genres']['genre'],
        );
        $songs = $this->answer('getSongsByGenre', ['genre' => 'Rock', 'count' => 5])['songsByGenre']['song'];
        self::assertSame(['Something', 'Get Back'], array_column($songs, 'title'));
        self::assertCount(1, $this->answer('getSongsByGenre', ['genre' => 'Rock', 'offset' => 1])['songsByGenre']['song']);
    }

    public function testArtistsAreIndexedWithoutTheirArticle(): void
    {
        $artists = $this->answer('getArtists')['artists'];
        self::assertSame(['A', 'B'], array_column($artists['index'], 'name'));
        self::assertSame(
            ['id' => $this->ids['The Beatles'], 'name' => 'The Beatles', 'albumCount' => 2],
            $artists['index'][1]['artist'][0],
        );

        $indexes = $this->answer('getIndexes')['indexes'];
        self::assertSame(['A', 'B'], array_column($indexes['index'], 'name'));
        self::assertIsInt($indexes['lastModified']);
        self::assertEqualsWithDelta(time() * 1000, $indexes['lastModified'], 60_000);
        self::assertSame($indexes['lastModified'], $this->answer('getIndexes')['indexes']['lastModified']);
    }

    public function testAnArtistListsTheirAlbumsByTagAndByFolder(): void
    {
        $artist = $this->answer('getArtist', ['id' => $this->ids['The Beatles']])['artist'];
        self::assertSame(2, $artist['albumCount']);
        self::assertSame(['Abbey Road', 'Let It Be'], array_column($artist['album'], 'name'));

        $folder = $this->answer('getMusicDirectory', ['id' => $this->ids['The Beatles']])['directory'];
        self::assertSame('The Beatles', $folder['name']);
        self::assertSame(['Abbey Road', 'Let It Be'], array_column($folder['child'], 'title'));
        self::assertSame([true, true], array_column($folder['child'], 'isDir'));

        $album = $this->answer('getMusicDirectory', ['id' => $folder['child'][0]['id']])['directory'];
        self::assertSame(['Abbey Road', $this->ids['The Beatles']], [$album['name'], $album['parent']]);
        self::assertSame(['Come Together', 'Something'], array_column($album['child'], 'title'));
    }

    /** Clients that keep a copy of the catalog page through an empty search. */
    #[DataProvider('emptyQueries')]
    public function testAnEmptySearchListsTheWholeCatalogPageByPage(string $query): void
    {
        $songs = [];
        foreach ([0, 3] as $offset) {
            $result = $this->answer('search3', ['query' => $query, 'songCount' => 3, 'songOffset' => $offset, 'artistCount' => 1, 'albumCount' => 0]);
            self::assertSame(['ABBA'], array_column($result['searchResult3']['artist'], 'name'));
            self::assertSame([], $result['searchResult3']['album']);
            array_push($songs, ...array_column($result['searchResult3']['song'], 'title'));
        }
        self::assertSame(['Something', 'Come Together', 'Get Back', 'Dancing Queen'], $songs);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyQueries(): iterable
    {
        yield 'empty' => [''];
        yield 'two quotation marks' => ['""'];
    }

    public function testASearchFindsArtistsAlbumsAndSongs(): void
    {
        self::assertSame(['The Beatles'], array_column($this->answer('search3', ['query' => 'Beatles'])['searchResult3']['artist'], 'name'));
        self::assertSame(['Arrival'], array_column($this->answer('search3', ['query' => 'arrival'])['searchResult3']['album'], 'name'));
        self::assertSame(['Let It Be'], array_column($this->answer('search3', ['query' => '"let it" be'])['searchResult3']['album'], 'name'));
        $older = $this->answer('search2', ['query' => 'arrival'])['searchResult2']['album'][0];
        self::assertSame(['Arrival', true, $this->ids['ABBA']], [$older['title'], $older['isDir'], $older['parent']]);
        self::assertSame(['Something'], array_column($this->answer('search3', ['query' => 'something'])['searchResult3']['song'], 'title'));
    }

    public function testEveryIdOfARepeatedParameterIsStarred(): void
    {
        $this->answer('star', 'id=' . $this->ids['Something'] . '&id=' . $this->ids['Get Back'] . '&albumId=' . $this->ids['Arrival'] . '&artistId=' . $this->ids['ABBA']);

        $starred = $this->answer('getStarred2')['starred2'];
        self::assertSame(['Get Back', 'Something'], array_column($starred['song'], 'title'));
        self::assertSame(['Arrival'], array_column($starred['album'], 'name'));
        self::assertSame(['ABBA'], array_column($starred['artist'], 'name'));
        self::assertEqualsWithDelta(time(), strtotime($starred['song'][0]['starred']), 60);
        self::assertSame(['Arrival'], array_column($this->answer('getAlbumList2', ['type' => 'starred'])['albumList2']['album'], 'name'));
        self::assertSame(['Arrival'], array_column($this->answer('getStarred')['starred']['album'], 'title'));

        $this->answer('unstar', 'id=' . $this->ids['Something'] . '&id=' . $this->ids['Get Back']);
        self::assertSame([], $this->answer('getStarred2')['starred2']['song']);
    }

    public function testNothingIsStarredWhenOneOfTheIdsDoesNotExist(): void
    {
        self::assertSame(70, $this->failure('star', 'id=' . $this->ids['Something'] . '&id=' . $this->ids['Taxman']));
        self::assertSame([], $this->answer('getStarred2')['starred2']['song']);
    }

    public function testARatingShowsOnTheItemWhereverTheItemIsListed(): void
    {
        $this->rate('Something', 4);
        $this->rate('Something', 2);
        $this->rate('Abbey Road', 5);
        $this->rate('The Beatles', 3);
        $this->answer('star', ['id' => $this->ids['Something'], 'albumId' => $this->ids['Abbey Road'], 'artistId' => $this->ids['The Beatles']]);
        $this->answer('savePlayQueue', $this->songs('id', 'Something'));
        $playlist = $this->answer('createPlaylist', 'name=Evening&' . $this->songs('songId', 'Something', 'Get Back'))['playlist'];
        $song = ['id' => $this->ids['Something']];
        $album = ['id' => $this->ids['Abbey Road']];
        $artist = ['id' => $this->ids['The Beatles']];

        self::assertSame(2, $this->answer('getSong', $song)['song']['userRating']);
        self::assertSame(5, $this->answer('getAlbum', $album)['album']['userRating']);
        self::assertSame(3, $this->answer('getArtist', $artist)['artist']['userRating']);
        self::assertSame(5, $this->answer('getMusicDirectory', $album)['directory']['userRating']);
        self::assertSame(3, $this->answer('getMusicDirectory', $artist)['directory']['userRating']);
        self::assertStringContainsString('userRating="2"', (string) $this->call('getSong', $song, null)->getContent());

        $rated = ['Something' => 2, 'Abbey Road' => 5, 'The Beatles' => 3];
        $lists = [
            'an album' => [$this->answer('getAlbum', $album)['album']['song'], 'title'],
            'an album folder' => [$this->answer('getMusicDirectory', $album)['directory']['child'], 'title'],
            'an artist' => [$this->answer('getArtist', $artist)['artist']['album'], 'name'],
            'an artist folder' => [$this->answer('getMusicDirectory', $artist)['directory']['child'], 'title'],
            'the artists' => [array_merge(...array_column($this->answer('getArtists')['artists']['index'], 'artist')), 'name'],
            'the indexes' => [array_merge(...array_column($this->answer('getIndexes')['indexes']['index'], 'artist')), 'name'],
            'a search' => [$this->answer('search3', ['query' => ''])['searchResult3']['song'], 'title'],
            'starred songs' => [$this->answer('getStarred2')['starred2']['song'], 'title'],
            'starred albums' => [$this->answer('getStarred2')['starred2']['album'], 'name'],
            'starred artists' => [$this->answer('getStarred2')['starred2']['artist'], 'name'],
            'a playlist' => [$this->answer('getPlaylist', ['id' => $playlist['id']])['playlist']['entry'], 'title'],
            'a play queue' => [$this->answer('getPlayQueue')['playQueue']['entry'], 'title'],
        ];
        foreach ($lists as $list => [$entries, $name]) {
            $shown = array_column($entries, 'userRating', $name);
            self::assertNotSame([], $shown, 'The rating shows in ' . $list . '.');
            self::assertSame(array_intersect_key($rated, $shown), array_intersect_key($shown, $rated), 'In ' . $list . ' each item has its own rating.');
            self::assertCount(count($shown), array_intersect_key($shown, $rated), 'An item without a rating has no such field in ' . $list . '.');
        }
    }

    public function testARatingOfZeroRemovesTheRatingAlsoWhenThereIsNone(): void
    {
        $this->rate('Arrival', 5);

        $this->rate('Arrival', 0);
        $this->rate('Arrival', 0);

        self::assertArrayNotHasKey('userRating', $this->answer('getAlbum', ['id' => $this->ids['Arrival']])['album']);
        self::assertSame([], $this->bestAlbums());
    }

    public function testAnItemTheMemberCannotSeeIsNotRated(): void
    {
        foreach ([$this->ids['Taxman'], $this->ids['Revolver'], str_repeat('x', 21), 'not-an-id'] as $id) {
            self::assertSame(70, $this->failure('setRating', ['id' => $id, 'rating' => 5]), $id);
        }
        foreach (['song', 'album', 'artist'] as $kind) {
            self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne("SELECT count(*) FROM {$kind}_ratings"));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function refusedRatings(): iterable
    {
        yield 'too high' => ['&rating=6'];
        yield 'below zero' => ['&rating=-1'];
        yield 'a word' => ['&rating=good'];
        yield 'a half star' => ['&rating=4.5'];
        yield 'empty' => ['&rating='];
        yield 'missing' => [''];
    }

    #[DataProvider('refusedRatings')]
    public function testARefusedRatingLeavesTheStoredOne(string $rating): void
    {
        $this->rate('Something', 4);

        self::assertSame(10, $this->failure('setRating', 'id=' . $this->ids['Something'] . $rating));
        self::assertSame(4, $this->answer('getSong', ['id' => $this->ids['Something']])['song']['userRating']);
    }

    public function testNoAnswerShowsWhatAnotherMemberRated(): void
    {
        $other = $this->createTestUser('other@baander.app', password: self::PASSWORD);
        $this->service(LibraryAccessPortInterface::class)->grant($other->getId(), $this->album('Arrival')->getLibrary()->getId());
        $this->rate('Arrival', 5);

        $album = (string) $this->call('getAlbum', 'id=' . $this->ids['Arrival'] . '&u=other@baander.app')->getContent();
        self::assertStringContainsString('Arrival', $album);
        self::assertStringNotContainsStringIgnoringCase('rating', $album);
        self::assertSame([], $this->answer('getAlbumList2', 'type=highest&u=other@baander.app')['albumList2']['album']);
        self::assertStringNotContainsString('averageRating', (string) $this->call('getAlbum', ['id' => $this->ids['Arrival']])->getContent());
    }

    public function testTheBestRatedAlbumsAreListedBestAndThenLatestFirstWithoutThoseOfALostLibrary(): void
    {
        $library = $this->library($this->member);
        $this->newAlbum($library, $this->artist('The Beatles'), 'Help!', 1965, [['Yesterday', 1, 'Rock', 125.0, 'mp3', 320_000]]);
        $this->rate('Let It Be', 3);
        $this->rate('Abbey Road', 5);
        $this->rate('Help!', 4);
        $this->rate('Arrival', 5);

        self::assertSame(['Arrival', 'Abbey Road', 'Help!', 'Let It Be'], $this->bestAlbums());
        self::assertSame(['Help!'], $this->bestAlbums('&size=1&offset=2'));

        $this->service(LibraryAccessPortInterface::class)->revoke($this->member->getId(), $library->getId());

        self::assertSame(70, $this->failure('setRating', ['id' => $this->ids['Help!'], 'rating' => 1]));
        self::assertSame(['Arrival', 'Abbey Road', 'Let It Be'], $this->bestAlbums());
        self::assertSame(['Let It Be'], $this->bestAlbums('&size=1&offset=2'));
        self::assertSame(['Arrival', 'Abbey Road', 'Let It Be'], array_column($this->answer('getAlbumList', ['type' => 'highest'])['albumList']['album'], 'title'));

        $this->service(LibraryAccessPortInterface::class)->grant($this->member->getId(), $library->getId());
        self::assertSame(['Arrival', 'Abbey Road', 'Help!', 'Let It Be'], $this->bestAlbums());
    }

    /** A client that was offline reports its plays together, each with its own time. */
    public function testReportedPlaysCountAndKeepTheirTimes(): void
    {
        $twoDaysAgo = time() - 172_800;
        $yesterday = time() - 86_400;
        $this->answer('scrobble', 'id=' . $this->ids['Something'] . '&id=' . $this->ids['Get Back'] . '&id=' . $this->ids['Something']
            . '&time=' . $yesterday * 1000 . '&time=' . $twoDaysAgo * 1000 . '&time=' . $twoDaysAgo * 1000);
        $this->answer('scrobble', ['id' => $this->ids['Dancing Queen'], 'submission' => 'false']);

        $played = $this->answer('getSong', ['id' => $this->ids['Something']])['song'];
        self::assertSame([2, $yesterday], [$played['playCount'], strtotime($played['played'])]);
        self::assertSame(['Abbey Road', 'Let It Be'], array_column($this->answer('getAlbumList2', ['type' => 'recent'])['albumList2']['album'], 'name'));
        $this->answer('scrobble', 'id=' . $this->ids['Get Back']);
        self::assertSame(['Let It Be', 'Abbey Road'], array_column($this->answer('getAlbumList2', ['type' => 'recent'])['albumList2']['album'], 'name'));
        $this->answer('scrobble', 'id=' . $this->ids['Get Back']);
        $frequent = $this->answer('getAlbumList2', ['type' => 'frequent'])['albumList2']['album'];
        self::assertSame([['Let It Be', 3], ['Abbey Road', 2]], array_map(static fn (array $album): array => [$album['name'], $album['playCount']], $frequent));
    }

    public function testAReportWithAnUnknownSongStillCountsTheOthers(): void
    {
        $this->answer('scrobble', 'id=' . $this->ids['Taxman'] . '&id=' . $this->ids['Something']);
        self::assertSame(1, $this->answer('getSong', ['id' => $this->ids['Something']])['song']['playCount']);
        self::assertSame(70, $this->failure('scrobble', ['id' => $this->ids['Taxman']]));
    }

    public function testAReportCountsTheOtherSongsWhenOneIsDeletedWhileItsPlayIsStored(): void
    {
        $gone = $this->song('Get Back')->getId();
        DeletedWhilePlayed::arrange($this->entityManager->getConnection(), $gone, 'songs', $gone);

        $this->answer('scrobble', 'id=' . $this->ids['Get Back'] . '&id=' . $this->ids['Something']);
        self::assertSame(1, $this->answer('getSong', ['id' => $this->ids['Something']])['song']['playCount']);
        self::assertSame(70, $this->failure('scrobble', ['id' => $this->ids['Get Back']]));
    }

    public function testLyricsComeFromTheSongOrFromAProvider(): void
    {
        $this->song('Dancing Queen')->setLyrics("[offset:500]\n[00:20.50]You can dance\n[00:23.00]\n[00:24.25]You can jive");
        $this->song('Taxman')->setLyrics('One, two, three, four');
        $this->entityManager->flush();
        $this->service(LyricsRepositoryInterface::class)->save(Lyrics::create($this->song('Something')->getId(), "Something in the way\nshe moves", 'lrclib'));

        self::assertSame(
            [['displayArtist' => 'ABBA', 'displayTitle' => 'Dancing Queen', 'lang' => 'und', 'synced' => true, 'line' => [
                ['start' => 20_000, 'value' => 'You can dance'],
                ['start' => 22_500, 'value' => ''],
                ['start' => 23_750, 'value' => 'You can jive'],
            ]]],
            $this->answer('getLyricsBySongId', ['id' => $this->ids['Dancing Queen']])['lyricsList']['structuredLyrics'],
        );
        $plain = $this->answer('getLyricsBySongId', ['id' => $this->ids['Something']])['lyricsList']['structuredLyrics'][0];
        self::assertSame([false, [['value' => 'Something in the way'], ['value' => 'she moves']]], [$plain['synced'], $plain['line']]);
        self::assertSame([], $this->answer('getLyricsBySongId', ['id' => $this->ids['Get Back']])['lyricsList']['structuredLyrics']);

        self::assertSame(
            ['artist' => 'ABBA', 'title' => 'Dancing Queen', 'value' => "You can dance\n\nYou can jive"],
            $this->answer('getLyrics', ['artist' => 'abba', 'title' => 'dancing queen'])['lyrics'],
        );
        self::assertSame("Something in the way\nshe moves", $this->answer('getLyrics', ['title' => 'Something'])['lyrics']['value']);
        self::assertSame(['value' => ''], $this->answer('getLyrics', ['artist' => 'The Beatles', 'title' => 'Dancing Queen'])['lyrics']);
        self::assertSame(['value' => ''], $this->answer('getLyrics', ['title' => 'Taxman'])['lyrics'], 'The lyrics of an unreadable song stay hidden.');

        $xml = new \SimpleXMLElement((string) $this->call('getLyricsBySongId', ['id' => $this->ids['Dancing Queen']], format: 'xml')->getContent());
        $line = $xml->lyricsList->structuredLyrics->line[2];
        self::assertSame(['23750', 'You can jive'], [(string) $line['start'], (string) $line]);
    }

    public function testTheInfoOfAnAlbumAndAnArtistIsTheCatalogsOwn(): void
    {
        $this->album('Abbey Road')->setAnnotation('Recorded in 1969');
        $this->album('Abbey Road')->setReleaseMbid('9162580e-5df4-32de-80cc-f45a8d8a9b1d');
        $this->artist('The Beatles')->setBiography('A group from Liverpool');
        $this->newAlbum($this->library(), $this->newArtist('The Kinks'), 'Lola Versus Powerman', 1970, [['Lola', 1, 'Rock', 241.0, 'mp3', 320_000]]);
        $this->recommend('Something', 'Dancing Queen', 0.7);
        $this->recommend('Something', 'Taxman', 0.9);
        $this->recommend('Something', 'Lola', 0.9);

        $info = ['notes' => 'Recorded in 1969', 'musicBrainzId' => '9162580e-5df4-32de-80cc-f45a8d8a9b1d'];
        self::assertSame($info, $this->answer('getAlbumInfo2', ['id' => $this->ids['Abbey Road']])['albumInfo']);
        self::assertSame($info, $this->answer('getAlbumInfo', ['id' => $this->ids['Something']])['albumInfo']);
        self::assertSame(['notes' => ''], $this->answer('getAlbumInfo2', ['id' => $this->ids['Arrival']])['albumInfo']);

        $similar = ['id' => $this->ids['ABBA'], 'name' => 'ABBA', 'albumCount' => 1];
        foreach (['The Beatles', 'Abbey Road', 'Something'] as $name) {
            self::assertSame(
                ['biography' => 'A group from Liverpool', 'similarArtist' => [$similar]],
                $this->answer('getArtistInfo2', ['id' => $this->ids[$name]])['artistInfo2'],
            );
        }
        $xml = new \SimpleXMLElement((string) $this->call('getArtistInfo', ['id' => $this->ids['The Beatles']], format: 'xml')->getContent());
        self::assertSame('A group from Liverpool', (string) $xml->artistInfo->biography);
        self::assertSame('ABBA', (string) $xml->artistInfo->similarArtist['name']);
    }

    public function testTopSongsAreTheOnesTheMemberPlayedMost(): void
    {
        $this->answer('scrobble', 'id=' . $this->ids['Get Back'] . '&id=' . $this->ids['Something'] . '&id=' . $this->ids['Get Back'] . '&id=' . $this->ids['Dancing Queen']);

        $byName = $this->answer('getTopSongs', ['artist' => 'the beatles'])['topSongs']['song'];
        self::assertSame(['Get Back', 'Something'], array_column($byName, 'title'));
        $byId = $this->answer('getTopSongs', ['id' => $this->ids['The Beatles'], 'count' => 1])['topSongs']['song'];
        self::assertSame(['Get Back'], array_column($byId, 'title'));
        self::assertSame([], $this->answer('getTopSongs', ['artist' => 'Nobody'])['topSongs']['song']);
        self::assertSame(70, $this->failure('getTopSongs', ['id' => $this->ids['Taxman']]));
        self::assertSame(10, $this->failure('getTopSongs'));
    }

    public function testSimilarSongsStartWithTheRecommendedOnes(): void
    {
        $this->recommend('Something', 'Dancing Queen', 0.4);
        $this->recommend('Something', 'Taxman', 0.9);
        $this->recommend('Something', 'Come Together', 0.3);
        $this->recommend('Something', 'Come Together', 0.3, 'genre');

        $similar = $this->answer('getSimilarSongs2', ['id' => $this->ids['Something'], 'count' => 2])['similarSongs2']['song'];
        self::assertSame(['Come Together', 'Dancing Queen'], array_column($similar, 'title'));
        $all = array_column($this->answer('getSimilarSongs', ['id' => $this->ids['Something']])['similarSongs']['song'], 'title');
        self::assertSame(['Come Together', 'Dancing Queen', 'Get Back'], $all, 'Another song of the genre fills the list up.');
        self::assertSame(
            ['Dancing Queen'],
            array_column($this->answer('getSimilarSongs2', ['id' => $this->ids['ABBA']])['similarSongs2']['song'], 'title'),
            'An artist without recommendations is played alone.',
        );

        $compiler = $this->newArtist('Various Artists');
        $this->entityManager->persist(new ArtistAlbumEntity($compiler, $this->album('Arrival'), 'primary', $compiler->getName()));
        $this->entityManager->flush();
        self::assertSame(
            [],
            $this->answer('getSimilarSongs2', ['id' => $this->ids['Various Artists']])['similarSongs2']['song'],
            'An artist credited on albums only exists, but has no song to go on from.',
        );
    }

    /** @return iterable<string, array{string, string}> a method that takes an ID and the item of the library the member cannot read */
    public static function unreadable(): iterable
    {
        yield 'album' => ['getAlbum', 'Revolver'];
        yield 'album folder' => ['getMusicDirectory', 'Revolver'];
        yield 'song' => ['getSong', 'Taxman'];
        yield 'lyrics' => ['getLyricsBySongId', 'Taxman'];
        yield 'album info' => ['getAlbumInfo2', 'Revolver'];
        yield 'artist info' => ['getArtistInfo2', 'Revolver'];
        yield 'similar songs' => ['getSimilarSongs2', 'Taxman'];
        yield 'stream' => ['stream', 'Taxman'];
        yield 'download' => ['download', 'Taxman'];
        yield 'cover' => ['getCoverArt', 'Revolver'];
    }

    #[DataProvider('unreadable')]
    public function testAnItemOfAnotherLibraryAndAMalformedIdAreNotFound(string $method, string $name): void
    {
        self::assertSame(70, $this->failure($method, ['id' => $this->ids[$name]]));
        self::assertSame(70, $this->failure($method, ['id' => 'not-an-id']));
        self::assertSame(10, $this->failure($method));
    }

    public function testAnAccountWithoutALibrarySeesAnEmptyCatalog(): void
    {
        $this->createTestUser('newcomer@baander.app', password: self::PASSWORD);
        $as = static fn (string $parameters = ''): string => $parameters . '&u=newcomer@baander.app';

        self::assertSame([], $this->answer('getArtists', $as())['artists']['index']);
        self::assertSame(0, $this->answer('getIndexes', $as())['indexes']['lastModified']);
        self::assertSame([], $this->answer('getAlbumList2', $as('type=newest'))['albumList2']['album']);
        self::assertSame([], $this->answer('getAlbumList2', $as('type=frequent'))['albumList2']['album']);
        self::assertSame([], $this->answer('getGenres', $as())['genres']['genre']);
        self::assertSame(['artist' => [], 'album' => [], 'song' => []], $this->answer('search3', $as('query='))['searchResult3']);
        self::assertSame(['scanning' => false, 'count' => 0], $this->answer('getScanStatus', $as())['scanStatus']);
        self::assertSame(['scanning' => false, 'count' => 4], $this->answer('getScanStatus')['scanStatus']);

        self::assertSame(70, $this->failure('createPlaylist', "name=Evening&songId={$this->ids['Something']}&u=newcomer@baander.app"));
        self::assertSame(70, $this->failure('savePlayQueue', "id={$this->ids['Something']}&u=newcomer@baander.app"));
    }

    public function testSongsOfALibraryTheMemberLostStayInTheirPlaylistButAreHiddenThereAndInTheQueue(): void
    {
        $library = $this->library($this->member);
        $this->newAlbum($library, $this->artist('The Beatles'), 'Help!', 1965, [['Yesterday', 1, 'Rock', 125.0, 'mp3', 320_000]]);
        $id = $this->answer('createPlaylist', 'name=Evening&' . $this->songs('songId', 'Yesterday', 'Something'))['playlist']['id'];
        $this->answer('savePlayQueue', $this->songs('id', 'Yesterday', 'Something') . '&current=' . $this->ids['Yesterday'] . '&position=5');

        $this->service(LibraryAccessPortInterface::class)->revoke($this->member->getId(), $library->getId());

        $playlist = $this->answer('getPlaylist', ['id' => $id])['playlist'];
        self::assertSame([1, ['Something']], [$playlist['songCount'], array_column($playlist['entry'], 'title')]);
        $queue = $this->answer('getPlayQueue')['playQueue'];
        self::assertSame([$this->ids['Something'], 0, ['Something']], [$queue['current'], $queue['position'], array_column($queue['entry'], 'title')]);
        $this->answer('updatePlaylist', "playlistId={$id}&name=Night&songIndexToRemove=0");
        self::assertSame(['Yesterday'], $this->titlesOf($id));
    }

    public function testStarsAndPlaysOfALibraryTheMemberLostAreHidden(): void
    {
        $library = $this->library($this->member);
        $this->newAlbum($library, $this->artist('The Beatles'), 'Help!', 1965, [['Yesterday', 1, 'Rock', 125.0, 'mp3', 320_000]]);
        $this->newAlbum($library, $this->newArtist('Nina Simone'), 'Pastel Blues', 1965, [['Sinnerman', 1, 'Jazz', 622.0, 'mp3', 320_000]]);
        $this->answer('star', ['id' => $this->ids['Yesterday'], 'albumId' => $this->ids['Help!'], 'artistId' => $this->ids['Nina Simone']]);
        $this->answer('scrobble', ['id' => $this->ids['Yesterday']]);
        $seen = function (): array {
            $starred = $this->answer('getStarred2')['starred2'];
            $albums = fn (string $type): array => array_column($this->answer('getAlbumList2', ['type' => $type])['albumList2']['album'], 'name');

            return [
                array_column($starred['song'], 'title'), array_column($starred['album'], 'name'), array_column($starred['artist'], 'name'),
                $albums('starred'), $albums('frequent'), $albums('recent'),
                array_column($this->answer('getTopSongs', ['artist' => 'The Beatles'])['topSongs']['song'], 'title'),
            ];
        };
        self::assertSame([['Yesterday'], ['Help!'], ['Nina Simone'], ['Help!'], ['Help!'], ['Help!'], ['Yesterday']], $seen());

        $this->service(LibraryAccessPortInterface::class)->revoke($this->member->getId(), $library->getId());

        self::assertSame([[], [], [], [], [], [], []], $seen());
    }

    public function testExtensionsAreListedWithoutSigningIn(): void
    {
        $answer = json_decode((string) $this->anonymousRequest('GET', '/rest/getOpenSubsonicExtensions?f=json')->getContent(), true, flags: JSON_THROW_ON_ERROR)['subsonic-response'];
        self::assertSame(['ok', true], [$answer['status'], $answer['openSubsonic']]);
        self::assertContains(['name' => 'songLyrics', 'versions' => [1]], $answer['openSubsonicExtensions']);
        self::assertContains(['name' => 'apiKeyAuthentication', 'versions' => [1]], $answer['openSubsonicExtensions']);
    }

    public function testAMemberSignsInWithAnEncodedPasswordOrASaltedToken(): void
    {
        $this->service(SubsonicCredentialAdministrationInterface::class)->setPassword('listener@baander.app', 'subsonic-password');
        $token = ['u' => 'listener@baander.app', 's' => 'c19b2d', 't' => md5('subsonic-passwordc19b2d'), 'f' => 'json'];

        foreach (['p=enc:' . bin2hex(self::PASSWORD) . '&u=listener@baander.app&f=json', http_build_query($token)] as $parameters) {
            self::assertStringContainsString('"status":"ok"', (string) $this->anonymousRequest('GET', '/rest/ping?' . $parameters)->getContent());
        }
        $this->client->request('POST', '/rest/ping.view', $token);
        self::assertStringContainsString('"status":"ok"', (string) $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusedSignIns(): iterable
    {
        yield 'no user name' => ['p=password123', 10];
        yield 'no password' => ['u=listener@baander.app', 10];
        yield 'a token without its salt' => ['u=listener@baander.app&t=0123456789abcdef0123456789abcdef', 10];
        yield 'a wrong password' => ['u=listener@baander.app&p=wrong', 40];
        yield 'a password that is not hexadecimal' => ['u=listener@baander.app&p=enc:xyz', 40];
        yield 'an unknown API key' => ['apiKey=x7k2m-9qwer-4tyh8-z3cvb-n5p6d', 44];
        yield 'an empty API key' => ['apiKey=', 10];
        yield 'an API key and a user name' => ['apiKey=key&u=listener@baander.app', 43];
        yield 'an API key and a password' => ['apiKey=key&p=secret', 43];
        yield 'an API key and a token' => ['apiKey=key&s=c19b2d&t=' . str_repeat('0', 32), 43];
        yield 'text that is not UTF-8' => ['u=%FF&p=password123', 10];
    }

    #[DataProvider('refusedSignIns')]
    public function testARefusedSignInNamesTheReason(string $parameters, int $code): void
    {
        $response = $this->anonymousRequest('GET', '/rest/ping?f=json&' . $parameters);
        self::assertSame(200, $response->getStatusCode());
        $answer = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['subsonic-response'];
        self::assertSame(['failed', $code], [$answer['status'], $answer['error']['code']]);
    }

    public function testAnAccountReadsOnlyItsOwnRightsAndPlaylists(): void
    {
        $user = $this->answer('getUser', ['username' => 'Listener@baander.app'])['user'];
        self::assertSame(
            ['listener@baander.app', false, true, true, true, true, true, [1]],
            [$user['username'], $user['adminRole'], $user['streamRole'], $user['downloadRole'], $user['playlistRole'], $user['commentRole'], $user['scrobblingEnabled'], $user['folder']],
        );
        self::assertSame(50, $this->failure('getUser', ['username' => 'someone@baander.app']));
        self::assertSame([], $this->answer('getPlaylists', ['username' => 'Listener@baander.app'])['playlists']['playlist']);
        self::assertSame(50, $this->failure('getPlaylists', ['username' => 'someone@baander.app']));
    }

    public function testAPlaylistTakesEachSongTheMemberSeesOnce(): void
    {
        $playlist = $this->answer('createPlaylist', 'name=Evening&' . $this->songs('songId', 'Dancing Queen', 'Taxman', 'Something', 'Dancing Queen') . '&songId=unknown')['playlist'];

        $expected = [
            'name' => 'Evening', 'owner' => 'listener@baander.app', 'public' => false, 'readonly' => false, 'songCount' => 2, 'duration' => 413,
        ];
        self::assertSame($expected, array_intersect_key($playlist, $expected));
        self::assertArrayNotHasKey('comment', $playlist);
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z\z/', $playlist['created']);
        self::assertSame([$this->answer('getSong', ['id' => $this->ids['Dancing Queen']])['song'], $this->answer('getSong', ['id' => $this->ids['Something']])['song']], $playlist['entry']);
        self::assertSame($playlist, $this->answer('getPlaylist', ['id' => $playlist['id']])['playlist']);
        unset($playlist['entry']);
        self::assertSame([$playlist], $this->answer('getPlaylists')['playlists']['playlist']);

        $xml = new \SimpleXMLElement((string) $this->call('getPlaylist', ['id' => $playlist['id']], format: null)->getContent())->playlist;
        self::assertSame(['Evening', '2', 'Something'], [(string) $xml['name'], (string) $xml['songCount'], (string) $xml->entry[1]['title']]);
    }

    public function testAnOwnerChangesTheirPlaylistAndDeletesIt(): void
    {
        $id = $this->answer('createPlaylist', 'name=Evening&' . $this->songs('songId', 'Something', 'Come Together', 'Get Back'))['playlist']['id'];

        self::assertArrayNotHasKey('playlist', $this->answer(
            'updatePlaylist',
            "playlistId={$id}&name=Night&comment=Slow+ones&public=true&songIndexToRemove=0&songIndexToRemove=2&" . $this->songs('songIdToAdd', 'Dancing Queen', 'Something'),
        ));
        $playlist = $this->answer('getPlaylist', ['id' => $id])['playlist'];
        self::assertSame(['Night', 'Slow ones', true], [$playlist['name'], $playlist['comment'], $playlist['public']]);
        self::assertSame(['Come Together', 'Dancing Queen', 'Something'], array_column($playlist['entry'], 'title'));

        $this->answer('updatePlaylist', "playlistId={$id}&name=&comment=");
        $playlist = $this->answer('getPlaylist', ['id' => $id])['playlist'];
        self::assertSame(['Night', true], [$playlist['name'], $playlist['public']]);
        self::assertArrayNotHasKey('comment', $playlist);

        $replaced = $this->answer('createPlaylist', "playlistId={$id}&name=Ignored&" . $this->songs('songId', 'Get Back', 'Something'))['playlist'];
        self::assertSame(['Night', ['Get Back', 'Something']], [$replaced['name'], array_column($replaced['entry'], 'title')]);
        self::assertSame([], $this->answer('createPlaylist', ['playlistId' => $id])['playlist']['entry']);

        $this->answer('deletePlaylist', ['id' => $id]);
        self::assertSame(70, $this->failure('getPlaylist', ['id' => $id]));
    }

    public function testACollaboratorChangesTheSongsTheySeeAndNothingElse(): void
    {
        $id = $this->sharedPlaylist('Something', 'Taxman', 'Dancing Queen');
        $shared = $this->answer('getPlaylist', ['id' => $id])['playlist'];
        self::assertSame(['Olivia Owner', false, 2, 413], [$shared['owner'], $shared['readonly'], $shared['songCount'], $shared['duration']]);

        $this->answer('createPlaylist', "playlistId={$id}&" . $this->songs('songId', 'Dancing Queen', 'Something'));
        self::assertSame(['Dancing Queen', 'Something', 'Taxman'], $this->titlesOf($id));

        // Clients send the facts they read along with every change of the songs.
        $this->answer('updatePlaylist', "playlistId={$id}&name=Shared&comment=&public=false&songIndexToRemove=1&" . $this->songs('songIdToAdd', 'Get Back'));
        self::assertSame(['Dancing Queen', 'Taxman', 'Get Back'], $this->titlesOf($id));

        self::assertSame(50, $this->failure('updatePlaylist', "playlistId={$id}&name=Mine&" . $this->songs('songIdToAdd', 'Something')));
        self::assertSame(70, $this->failure('updatePlaylist', "playlistId={$id}&songIndexToRemove=0&songIndexToRemove=2"));
        self::assertSame(50, $this->failure('deletePlaylist', ['id' => $id]));
        self::assertSame(['Dancing Queen', 'Taxman', 'Get Back'], $this->titlesOf($id));
    }

    public function testACollaboratorOnlyReadsWhileTheOwnerHasCollaborationTurnedOff(): void
    {
        $id = $this->sharedPlaylist('Something');
        $this->entityManager->getConnection()->executeStatement('UPDATE playlists SET is_collaborative = false WHERE public_id = ?', [$id]);

        self::assertSame([true], array_column($this->answer('getPlaylists')['playlists']['playlist'], 'readonly'));
        self::assertTrue($this->answer('getPlaylist', ['id' => $id])['playlist']['readonly']);
        self::assertSame(50, $this->failure('updatePlaylist', "playlistId={$id}&" . $this->songs('songIdToAdd', 'Get Back')));
        self::assertSame(50, $this->failure('createPlaylist', "playlistId={$id}&" . $this->songs('songId', 'Get Back')));
        self::assertSame(['Something'], $this->titlesOf($id));
    }

    public function testAMemberWithAsManyPlaylistsAsAllowedGetsAPlainError(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO playlists (id, public_id, user_id, name, created_at, updated_at)
                SELECT gen_random_uuid(), 'playlist-' || lpad(number::text, 12, '0'), ?, 'Playlist ' || number, now(), now() FROM generate_series(1, 1000) number
                SQL,
            [$this->member->getId()->toString()],
        );

        self::assertSame(0, $this->failure('createPlaylist', 'name=One+more'));
    }

    public function testAPlaylistOfSomeoneElseIsNotFoundByAnyMethodNotEvenByAnAdministrator(): void
    {
        $id = $this->sharedPlaylist('Something');
        $administrator = $this->createTestUser('admin@baander.app', password: self::PASSWORD);
        $administrator->replaceRoles(['ROLE_ADMIN']);
        $this->userRepository->save($administrator);

        foreach ([
            ['getPlaylist', "id={$id}"],
            ['createPlaylist', "playlistId={$id}"],
            ['updatePlaylist', "playlistId={$id}&name=Mine"],
            ['deletePlaylist', "id={$id}"],
        ] as [$method, $parameters]) {
            self::assertSame(70, $this->failure($method, $parameters . '&u=admin@baander.app'), $method);
        }
        self::assertSame([], $this->answer('getPlaylists', 'u=admin@baander.app')['playlists']['playlist']);
        self::assertSame(['Something'], $this->titlesOf($id));
    }

    public function testASmartPlaylistIsReadOnly(): void
    {
        $playlist = Playlist::create('Nineties', $this->member->getId(), isSmart: true);
        $this->service(PlaylistRepositoryInterface::class)->save($playlist);
        $id = $playlist->getPublicId()->toString();

        self::assertTrue($this->answer('getPlaylist', ['id' => $id])['playlist']['readonly']);
        self::assertSame(50, $this->failure('updatePlaylist', "playlistId={$id}&" . $this->songs('songIdToAdd', 'Something')));
    }

    /** @return iterable<string, array{string, string, int}> with {playlist} in place of the ID of a playlist that holds "Something" */
    public static function refusedLists(): iterable
    {
        yield 'a playlist without a name' => ['createPlaylist', '', 10];
        yield 'a playlist with a blank name' => ['createPlaylist', 'name=%20', 10];
        yield 'a playlist with a name that is too long' => ['createPlaylist', 'name=' . str_repeat('a', 256), 10];
        yield 'a playlist of songs that nobody has' => ['createPlaylist', 'name=Evening&songId=unknown', 70];
        yield 'a replacement by songs that nobody has' => ['createPlaylist', 'playlistId={playlist}&songId=unknown', 70];
        yield 'a blank new name' => ['updatePlaylist', 'playlistId={playlist}&name=%20', 10];
        yield 'a comment that is too long' => ['updatePlaylist', 'playlistId={playlist}&comment=' . str_repeat('a', 2_001), 10];
        yield 'a mark that is neither true nor false' => ['updatePlaylist', 'playlistId={playlist}&public=maybe', 10];
        yield 'a place without a song' => ['updatePlaylist', 'playlistId={playlist}&name=New&songIndexToRemove=1', 70];
        yield 'an addition of songs that nobody has' => ['updatePlaylist', 'playlistId={playlist}&name=New&songIdToAdd=unknown', 70];
        yield 'a queue whose current song is not in it' => ['savePlayQueue', 'id={song}&current=unknown', 10];
        yield 'a queue of songs that nobody has' => ['savePlayQueue', 'id=unknown&current=unknown', 70];
        yield 'a queue without the current place' => ['savePlayQueueByIndex', 'id={song}', 10];
        yield 'a queue with a place beyond its end' => ['savePlayQueueByIndex', 'id={song}&currentIndex=1', 10];
        yield 'a queue with a place before its start' => ['savePlayQueueByIndex', 'id={song}&currentIndex=-1', 10];
        yield 'a place in an empty queue' => ['savePlayQueueByIndex', 'currentIndex=0', 10];
        yield 'more stars than one request stores' => ['star', 'id={song}' . str_repeat('&id={song}', 3_000), 10];
        yield 'more plays than one request stores' => ['scrobble', 'id={song}' . str_repeat('&id={song}', 3_000), 10];
        yield 'a queue that is too long' => ['savePlayQueueByIndex', 'currentIndex=0' . str_repeat('&id={song}', 10_001), 10];
    }

    #[DataProvider('refusedLists')]
    public function testARefusedListChangesNothing(string $method, string $parameters, int $code): void
    {
        $this->answer('savePlayQueue', $this->songs('id', 'Something'));
        $id = $this->answer('createPlaylist', 'name=Before&' . $this->songs('songId', 'Something'))['playlist']['id'];

        $parameters = str_replace(['{playlist}', '{song}'], [$id, $this->ids['Get Back']], $parameters);
        self::assertSame($code, $this->failure($method, $parameters));

        self::assertSame(['Before'], array_column($this->answer('getPlaylists')['playlists']['playlist'], 'name'));
        self::assertSame(['Something'], array_column($this->answer('getPlaylist', ['id' => $id])['playlist']['entry'], 'title'));
        self::assertSame(['Something'], array_column($this->answer('getPlayQueue')['playQueue']['entry'], 'title'));
    }

    public function testAPlayQueueGoesFromOneClientToAnother(): void
    {
        self::assertContains(['name' => 'indexBasedQueue', 'versions' => [1]], $this->answer('getOpenSubsonicExtensions')['openSubsonicExtensions']);
        $none = ['position' => 0, 'username' => 'listener@baander.app', 'changed' => '1970-01-01T00:00:00.000Z', 'changedBy' => '', 'entry' => []];
        self::assertSame([$none, $none], [$this->answer('getPlayQueue')['playQueue'], $this->answer('getPlayQueueByIndex')['playQueueByIndex']]);

        $this->answer('savePlayQueueByIndex', $this->songs('id', 'Something', 'Get Back', 'Something') . '&currentIndex=2&position=30000');
        $queue = $this->answer('getPlayQueueByIndex')['playQueueByIndex'];
        self::assertSame([2, 30_000, 'test'], [$queue['currentIndex'], $queue['position'], $queue['changedBy']]);
        self::assertGreaterThan('2026', $queue['changed']);
        self::assertSame(['Something', 'Get Back', 'Something'], array_column($queue['entry'], 'title'));
        self::assertSame($this->ids['Something'], $this->answer('getPlayQueue')['playQueue']['current']);

        $this->answer('savePlayQueue', $this->songs('id', 'Dancing Queen', 'Taxman', 'Get Back', 'Get Back') . '&current=' . $this->ids['Get Back'] . '&position=5');
        $queue = $this->answer('getPlayQueueByIndex')['playQueueByIndex'];
        self::assertSame([1, 5, ['Dancing Queen', 'Get Back', 'Get Back']], [$queue['currentIndex'], $queue['position'], array_column($queue['entry'], 'title')]);

        $this->entityManager->remove($this->song('Get Back'));
        $this->entityManager->flush();
        $queue = $this->answer('getPlayQueue')['playQueue'];
        self::assertSame([$this->ids['Dancing Queen'], 0, ['Dancing Queen']], [$queue['current'], $queue['position'], array_column($queue['entry'], 'title')]);

        $this->answer('savePlayQueue');
        self::assertSame($none, $this->answer('getPlayQueue')['playQueue']);
    }

    private function rate(string $name, int $rating): void
    {
        $this->answer('setRating', ['id' => $this->ids[$name], 'rating' => $rating]);
    }

    /** @return list<string> */
    private function bestAlbums(string $parameters = ''): array
    {
        return array_column($this->answer('getAlbumList2', 'type=highest' . $parameters)['albumList2']['album'], 'name');
    }

    /** The titles' IDs as repeated parameters. */
    private function songs(string $parameter, string ...$titles): string
    {
        return implode('&', array_map(fn (string $title): string => "{$parameter}={$this->ids[$title]}", $titles));
    }

    /**
     * A playlist "Shared" of another member, with this one as its collaborator.
     *
     * @return string its public ID
     */
    private function sharedPlaylist(string ...$titles): string
    {
        $owner = $this->createTestUser('owner@baander.app', name: 'Olivia Owner');
        $playlist = Playlist::create('Shared', $owner->getId(), isCollaborative: true);
        $playlist->addCollaborator($this->member->getId());
        $playlist->setSongs(array_map(fn (string $title) => $this->song($title)->getId(), $titles));
        $this->service(PlaylistRepositoryInterface::class)->save($playlist);

        return $playlist->getPublicId()->toString();
    }

    /** @return list<string> the titles of every song in the playlist */
    private function titlesOf(string $playlist): array
    {
        /** @var list<string> $titles */
        $titles = $this->entityManager->getConnection()->fetchFirstColumn(
            <<<'SQL'
                SELECT song.title FROM playlists playlist
                JOIN playlist_song entry ON entry.playlist_id = playlist.id
                JOIN songs song ON song.id = entry.song_id
                WHERE playlist.public_id = ? ORDER BY entry.position, entry.song_id
                SQL,
            [$playlist],
        );

        return $titles;
    }

    /**
     * @param array<string, int|string>|string $parameters as an array, or as a query string for repeated names
     *
     * @return array<string, mixed>
     */
    private function answer(string $method, array|string $parameters = []): array
    {
        $answer = json_decode((string) $this->call($method, $parameters)->getContent(), true, flags: JSON_THROW_ON_ERROR)['subsonic-response'];
        self::assertSame('ok', $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer;
    }

    /** @param array<string, int|string>|string $parameters */
    private function failure(string $method, array|string $parameters = []): int
    {
        $answer = json_decode((string) $this->call($method, $parameters)->getContent(), true, flags: JSON_THROW_ON_ERROR)['subsonic-response'];
        self::assertSame('failed', $answer['status']);

        return $answer['error']['code'];
    }

    /** @param array<string, int|string>|string $parameters */
    private function call(string $method, array|string $parameters, ?string $format = 'json'): Response
    {
        $query = is_string($parameters) ? $parameters : http_build_query($parameters);
        $user = preg_match('/(?:^|&)u=/', $query) === 1 ? '' : '&u=listener@baander.app';
        $response = $this->anonymousRequest(
            'GET',
            "/rest/{$method}?{$query}{$user}&p=" . self::PASSWORD . '&v=1.16.1&c=test' . ($format === null ? '' : '&f=' . $format),
        );
        self::assertSame(200, $response->getStatusCode(), $method);

        return $response;
    }

    private function library(?User $reader = null): LibraryEntity
    {
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Music', 'music-' . $suffix, '/media/music-' . $suffix, 'music', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();
        if ($reader !== null) {
            $this->service(LibraryAccessPortInterface::class)->grant($reader->getId(), $library->getId());
        }

        return $library;
    }

    private function newArtist(string $name): ArtistEntity
    {
        $artist = new ArtistEntity(new PublicId(), $name);
        $this->entityManager->persist($artist);
        $this->ids[$name] = $artist->getPublicId()->toString();

        return $artist;
    }

    /** @param list<array{string, int, string, float, string, int}> $songs title, track, genre, length, suffix and bitrate */
    private function newAlbum(LibraryEntity $library, ArtistEntity $artist, string $title, int $year, array $songs): void
    {
        $album = new AlbumEntity(new PublicId(), $library, $title, 'album');
        $album->setYear($year);
        $this->entityManager->persist($album);
        $this->entityManager->persist(new ArtistAlbumEntity($artist, $album, 'primary', $artist->getName()));
        $this->ids[$title] = $album->getPublicId()->toString();
        foreach ($songs as [$name, $track, $genre, $length, $suffix, $bitrate]) {
            $song = new SongEntity(new PublicId(), $album, $name, "/media/{$title}/{$name}.{$suffix}", 1_000, 'audio/' . $suffix);
            $song->setTrack($track);
            $song->setLength($length);
            $song->setBitrate($bitrate);
            $this->entityManager->persist($song);
            $this->entityManager->persist(new ArtistSongEntity($artist, $song, 'primary', $artist->getName()));
            $this->entityManager->persist(new GenreSongEntity($this->genre($genre), $song));
            $this->ids[$name] = $song->getPublicId()->toString();
        }
        $this->entityManager->flush();
    }

    private function genre(string $name): GenreEntity
    {
        $genre = $this->entityManager->getRepository(GenreEntity::class)->findOneBy(['name' => $name]);
        if ($genre === null) {
            $genre = new GenreEntity($name, strtolower($name));
            $this->entityManager->persist($genre);
            $this->entityManager->flush();
        }

        return $genre;
    }

    private function song(string $title): SongEntity
    {
        return $this->stored(SongEntity::class, $title);
    }

    private function album(string $title): AlbumEntity
    {
        return $this->stored(AlbumEntity::class, $title);
    }

    private function artist(string $name): ArtistEntity
    {
        return $this->stored(ArtistEntity::class, $name);
    }

    private function recommend(string $source, string $target, float $score, string $name = 'content'): void
    {
        $this->entityManager->persist(new RecommendationEntity(
            'song',
            $this->song($source)->getId()->toString(),
            'song',
            $this->song($target)->getId()->toString(),
            name: $name,
            score: $score,
        ));
        $this->entityManager->flush();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $entity
     *
     * @return T
     */
    private function stored(string $entity, string $name): object
    {
        $item = $this->entityManager->getRepository($entity)->findOneBy(['publicId' => PublicId::fromString($this->ids[$name])]);
        self::assertNotNull($item);

        return $item;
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
