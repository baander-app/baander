<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Command\RecordPartyHistoryCommand;
use App\Activity\Infrastructure\Doctrine\Repository\ResumePositionRepository;
use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Catalog\Application\Command\Album\DeleteAlbumCommand;
use App\Catalog\Application\Command\Song\DeleteSongCommand;
use App\Library\Application\Command\DeleteLibraryCommand;
use App\Library\Domain\ValueObject\LibraryType;
use App\Party\Application\Command\AddPartyItemCommand;
use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Application\DTO\PartyMediaType;
use App\Party\Domain\ValueObject\PartyKind;
use App\Playlist\Application\Command\AddSongCommand;
use App\Playlist\Application\Command\CreatePlaylistCommand;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Library\AlbumsToMerge;
use App\Tests\Fixtures\Library\RacesTitleDeletion;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Each part of a library's deletion takes the accounts, then the parties, playlists and collections that hold its
 * titles, then the titles in ID order, and only then members' rows of them. The deletion of an album or a song keeps the
 * same order. Each test makes one meet another writer between two locks of that writer, and both complete without a
 * deadlock.
 */
final class LibraryDeletionRaceTest extends TestCase
{
    use RacesTitleDeletion;

    /** @return iterable<string, array{LibraryType}> */
    public static function types(): iterable
    {
        foreach (LibraryType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    #[DataProvider('types')]
    public function testAnAccountDeletionBesideAPart(LibraryType $type): void
    {
        $library = $this->library($type->value);
        [$table, $row] = $this->title($type, $library['id']);
        foreach ([$this->leaving, $this->staying] as $member) {
            $this->insert($table, ['user_id' => $member['id'], ...$row]);
        }
        $this->hold($table, 'user_id = ?', $this->staying['id']);
        $deletion = $this->start(new DeleteLibraryCommand($library['public_id']));
        $this->assertWaitsAt($table, $deletion);

        $departure = $this->start(new DeleteUserCommand($this->leaving['public_id']));
        $this->assertWaitsAt('advisory', $departure, 'The account deletion waits before it holds a row of the member.');
        $this->gate->rollBack();

        $this->assertAllComplete($deletion, $departure);
        $this->assertGone('libraries', $library['id']);
        $this->assertGone('users', $this->leaving['id']);
    }

    /** The library's own row goes last, with what members have of the library itself. */
    public function testAnAccountDeletionBesideTheLastPart(): void
    {
        $library = $this->library('podcast');
        foreach ([$this->leaving, $this->staying] as $member) {
            $this->insert('user_library_access', ['library_id' => $library['id'], 'user_id' => $member['id']]);
        }
        $this->hold('user_library_access', 'user_id = ?', $this->staying['id']);
        $deletion = $this->start(new DeleteLibraryCommand($library['public_id']));
        $this->assertWaitsAt('user_library_access', $deletion);

        $departure = $this->start(new DeleteUserCommand($this->leaving['public_id']));
        $this->assertWaitsAt('advisory', $departure);
        $this->gate->rollBack();

        $this->assertAllComplete($deletion, $departure);
        $this->assertGone('libraries', $library['id']);
    }

    /**
     * Each transaction that refers to the library begins before the one ahead of it ends, as those of several imports
     * can, and passes a deletion that waits for the row. PostgreSQL bounds the wait for each one, not for all of them,
     * and a wait for one of 20 milliseconds is within the bound.
     *
     * @param int $looks at the deletion, 5 milliseconds apart, before the next transaction begins
     */
    #[TestWith([20])]
    #[TestWith([2])]
    public function testARowThatAlwaysSomebodyShares(int $looks): void
    {
        $library = $this->library('podcast');
        $share = static function (Connection $session) use ($library): void {
            $session->beginTransaction();
            self::assertSame(1, $session->fetchOne('SELECT 1 FROM libraries WHERE id = ? FOR KEY SHARE', [$library['id']]));
        };
        $this->title(LibraryType::Podcast, $library['id']);
        $key = (string) random_int(1, PHP_INT_MAX);
        $step = fn (string $function): mixed => $this->observer()->fetchOne("SELECT {$function}(CAST(? AS bigint))", [$key]);
        $step('pg_advisory_lock');
        $deletion = $this->start(new DeleteLibraryCommand($library['public_id']), $key, patient: false);
        $this->assertWaitsAt('advisory', $deletion, 'The transaction that claims the library.');
        $step('pg_advisory_unlock');
        $step('pg_advisory_lock');
        $share($this->gate);
        $step('pg_advisory_unlock');

        $longest = 0.0;
        $end = null;
        for ($turn = 0; microtime(true) < ($end ?? PHP_FLOAT_MAX); ++$turn) {
            [$leaves, $comes] = $turn % 2 === 0 ? [$this->gate, $this->writer] : [$this->writer, $this->gate];
            $share($comes);
            for ($look = 0; $look < $looks; ++$look) {
                [$seconds, $waits] = $this->observer()->fetchNumeric(
                    "SELECT extract(epoch FROM clock_timestamp() - xact_start)::float8, wait_event_type = 'Lock' AND query LIKE '%FROM libraries%FOR UPDATE' FROM pg_stat_activity WHERE application_name = ? AND xact_start IS NOT NULL",
                    [$deletion['application']],
                ) ?: [0.0, false];
                $longest = max($longest, $seconds);
                $end ??= $waits === true ? microtime(true) + 3 : null;
                usleep(5000);
            }
            $leaves->commit();
            self::assertTrue(proc_get_status($deletion['process'])['running'], $this->outputOf($deletion));
        }
        array_map(static fn (Connection $session): mixed => $session->isTransactionActive() ? $session->commit() : null, [$this->gate, $this->writer]);

        $this->assertAllComplete($deletion);
        $this->assertGone('libraries', $library['id']);
        self::assertLessThan(1.0, $longest, 'The deletion holds its locks for a moment, and not until the row is free.');
    }

    /** @return iterable<string, array{string}> what goes: the table of the row that the deletion names */
    public static function musicDeletions(): iterable
    {
        yield 'the library' => ['libraries'];
        yield 'the album' => ['albums'];
    }

    /** @return iterable<string, array{string}> */
    public static function songDeletions(): iterable
    {
        yield from self::musicDeletions();
        yield 'the song' => ['songs'];
    }

    /** The save holds the playlist and its entries when it adds the other song. */
    #[DataProvider('musicDeletions')]
    public function testAPlaylistThatGetsAnotherOfTheSongs(string $table): void
    {
        $library = $this->library('music');
        [$listed, $added] = $this->songs($library['id'], 2);
        $playlist = $this->insert('playlists', ['user_id' => $this->leaving['id'], 'name' => 'Svantes viser', 'is_collaborative' => 'true']);
        $this->insert('playlist_song', ['playlist_id' => $playlist['id'], 'song_id' => $listed['id'], 'position' => 1]);
        $this->insert('playlist_collaborators', ['playlist_id' => $playlist['id'], 'user_id' => $this->staying['id']]);
        // A save locks the collaborators between the entries it read and those it writes.
        $this->hold('playlist_collaborators', 'playlist_id = ?', $playlist['id']);
        $save = $this->start(new AddSongCommand(Uuid::fromString($playlist['id']), Uuid::fromString($added['id']), Uuid::fromString($this->leaving['id']), LibraryReadScope::unrestricted()));
        $this->assertWaitsAt('playlist_collaborators', $save);

        $deletion = $this->startDeletion($table, $added['id']);
        $this->assertWaitsAt('playlists', $deletion);
        $this->gate->rollBack();

        $this->assertAllComplete($save, $deletion);
        $this->assertGone('songs', $added['id']);
    }

    /** The merge holds both albums when it comes to the playlists of the song that they both have. */
    #[DataProvider('songDeletions')]
    public function testAnAlbumMerge(string $table): void
    {
        $library = $this->library('music');
        [$kept] = $this->songs($library['id'], 1);
        [$duplicate] = $this->songs($library['id'], 1);
        $this->observer()->executeStatement("UPDATE songs SET hash = 'one file' WHERE id IN (?, ?)", [$kept['id'], $duplicate['id']]);
        $playlist = $this->insert('playlists', ['user_id' => $this->leaving['id'], 'name' => 'Svantes viser']);
        foreach ([$kept, $duplicate] as $position => $song) {
            $this->insert('playlist_song', ['playlist_id' => $playlist['id'], 'song_id' => $song['id'], 'position' => $position]);
        }
        $this->insert('song_loves', ['user_id' => $this->staying['id'], 'song_id' => $duplicate['id']]);
        $this->hold('song_loves', 'user_id = ?', $this->staying['id']);
        $album = fn (array $song): Uuid => $this->observer()->fetchOne('SELECT album_id FROM songs WHERE id = ?', [$song['id']]) |> Uuid::fromString(...);
        $merge = $this->start(new AlbumsToMerge($album($kept), $album($duplicate)));
        $this->assertWaitsAt('song_loves', $merge);

        $deletion = $this->startDeletion($table, $kept['id']);
        $this->assertWaitsAt('albums', $deletion);
        $this->gate->rollBack();

        $this->assertAllComplete($merge, $deletion);
        $this->assertGone('songs', $kept['id']);
    }

    /** Its foreign keys take the songs, which the deletion takes in ID order. */
    public function testANewPlaylistWithItsSongsInAnotherOrder(): void
    {
        $library = $this->library('music');
        $songs = $this->songs($library['id'], 3);
        $this->hold('songs', 'id = ?', $songs[1]['id']);
        $save = $this->start(new CreatePlaylistCommand(
            name: 'Svantes viser',
            userId: Uuid::fromString($this->leaving['id']),
            songIds: array_reverse($songs) |> (static fn (array $songs): array => array_map(static fn (array $song): Uuid => Uuid::fromString($song['id']), $songs)),
            scope: LibraryReadScope::unrestricted(),
        ));
        $this->assertWaitsAt('songs', $save);

        $deletion = $this->start(new DeleteLibraryCommand($library['public_id']));
        $this->assertWaitsAt('songs', $deletion);
        $this->gate->rollBack();

        $this->assertAllComplete($save, $deletion);
        $this->assertGone('songs', $songs[0]['id']);
    }

    /** The foreign keys of its items take the songs, which the deletion takes in ID order. */
    #[DataProvider('musicDeletions')]
    public function testANewPartyWithItsSongsInAnotherOrder(string $table): void
    {
        $songs = $this->songsForTheParty();
        $queue = array_map(static fn (array $song): PartyMediaReference => new PartyMediaReference(PartyMediaType::Song, PublicId::fromString($song['public_id'])), array_reverse($songs));

        $this->hold('songs', 'id = ?', $songs[1]['id']);
        $party = $this->start(new CreatePartySessionCommand(Uuid::fromString($this->leaving['id']), PartyKind::Jam, $queue[0], array_slice($queue, 1)));

        $this->assertTakesTheSongsInTheOrderOfADeletion($party, $table, $songs);
        $session = (string) $this->observer()->fetchOne('SELECT id FROM party_sessions WHERE host_user_id = ?', [$this->leaving['id']]);
        $this->committed['party_sessions'][] = $session;
        $names = $this->observer()->fetchFirstColumn('SELECT title FROM party_items WHERE session_id = ? ORDER BY position', [$session]);
        self::assertSame(['Vise 3', 'Vise 2', 'Vise 1'], $names, 'The queue keeps its order.');
    }

    /** A turn of the party adds the tracks of the album at once. */
    #[DataProvider('musicDeletions')]
    public function testAnAlbumThatAPartyQueues(string $table): void
    {
        $songs = $this->songsForTheParty();
        foreach ($songs as $number => $song) {
            $this->observer()->executeStatement('UPDATE songs SET track = ? WHERE id = ?', [3 - $number, $song['id']]);
        }
        $album = (string) $this->observer()->fetchOne('SELECT album.public_id FROM albums album JOIN songs song ON song.album_id = album.id WHERE song.id = ?', [$songs[0]['id']]);
        $another = $this->library('music');
        $this->insert('user_library_access', ['library_id' => $another['id'], 'user_id' => $this->leaving['id']]);
        $playing = new PartyMediaReference(PartyMediaType::Song, PublicId::fromString($this->songs($another['id'], 1)[0]['public_id']));
        $host = Uuid::fromString($this->leaving['id']);
        $this->bus()->dispatch(new CreatePartySessionCommand($host, PartyKind::Jam, $playing));
        $session = (string) $this->observer()->fetchOne('SELECT id FROM party_sessions WHERE host_user_id = ?', [$this->leaving['id']]);
        $this->committed['party_sessions'][] = $session;

        $this->hold('songs', 'id = ?', $songs[1]['id']);
        $turn = $this->start(new AddPartyItemCommand(Uuid::fromString($session), $host, Uuid::v7(), new PartyMediaReference(PartyMediaType::Album, PublicId::fromString($album))));

        $this->assertTakesTheSongsInTheOrderOfADeletion($turn, $table, $songs);
    }

    /** A party's song is a play of each member who followed it: some have a play of it already, and others get their first. */
    #[DataProvider('songDeletions')]
    public function testThePlaysOfAPartysMembers(string $table): void
    {
        $library = $this->library('music');
        [$song] = $this->songs($library['id'], 1);
        $second = $this->member('Birgitte Price');
        foreach ([$this->leaving, $second, $this->staying] as $member) {
            $this->insert('user_library_access', ['library_id' => $library['id'], 'user_id' => $member['id']]);
        }
        foreach ([$this->leaving, $second] as $member) {
            $this->insert('media_activities', ['user_id' => $member['id'], 'activity_type' => 'play', 'song_id' => $song['id']]);
        }
        $this->hold('media_activities', 'user_id = ?', $second['id']);
        $history = $this->start(new RecordPartyHistoryCommand(
            array_map(static fn (array $member): Uuid => Uuid::fromString($member['id']), [$this->leaving, $second, $this->staying]),
            null,
            Uuid::fromString($song['id']),
            new DateTimeImmutable(),
        ));
        $this->assertWaitsAt('media_activities', $history);

        $deletion = $this->startDeletion($table, $song['id']);
        $this->assertWaitsAt($table === 'songs' ? 'songs' : 'albums', $deletion);
        $this->gate->rollBack();

        $this->assertAllComplete($history, $deletion);
        $this->assertGone('songs', $song['id']);
        self::assertSame(1, $this->observer()->fetchOne('SELECT play_count FROM media_activities WHERE user_id = ?', [$this->staying['id']]), 'The first play was stored before the song went.');
    }

    /** As PartyTimelines stores a turn: a played item and then an added one. */
    #[DataProvider('songDeletions')]
    public function testAPartyTurnThatQueuesTheSongAgain(string $table): void
    {
        [$song] = $this->songs($this->library('music')['id'], 1);
        $party = $this->insert('party_sessions', ['host_user_id' => $this->leaving['id'], 'kind' => 'jam', 'play_state' => 'stopped']);
        $item = ['session_id' => $party['id'], 'media_kind' => 'song', 'song_id' => $song['id']];
        $played = $this->insert('party_items', $item + ['position' => 1, 'state' => 'queued']);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('SELECT 1 FROM party_sessions WHERE id = ? FOR UPDATE', [$party['id']]);
        $this->writer->executeStatement("UPDATE party_items SET state = 'played' WHERE id = ?", [$played['id']]);

        $deletion = $this->startDeletion($table, $song['id']);
        $this->assertWaitsAt('party_sessions', $deletion);
        $this->writer->insert('party_items', $item + [
            'id' => Uuid::v7()->toString(), 'public_id' => new PublicId()->toString(), 'position' => 2, 'state' => 'queued', 'title' => 'Lad mig blive', 'added_at' => 'now',
        ]);
        $this->writer->commit();

        $this->assertAllComplete($deletion);
        $this->assertGone('songs', $song['id']);
    }

    /** A save writes the entries in the order of their places, and the cascade takes them in that of the movies. */
    public function testACollectionThatIsSortedAgain(): void
    {
        $library = $this->library('movie');
        $movies = $this->movies($library['id'], 2);
        $collection = $this->insert('personal_movie_collections', ['user_id' => $this->leaving['id'], 'name' => 'Danske klassikere', 'revision' => 1]);
        foreach ($movies as $position => $movie) {
            $this->insert('personal_movie_collection_items', ['collection_id' => $collection['id'], 'movie_id' => $movie['id'], 'position' => $position]);
        }
        $place = fn (array $movie, int $position): int|string => $this->writer->executeStatement(
            'UPDATE personal_movie_collection_items SET position = ? WHERE collection_id = ? AND movie_id = ?',
            [$position, $collection['id'], $movie['id']],
        );
        $this->writer->beginTransaction();
        $this->writer->executeStatement('SELECT 1 FROM personal_movie_collections WHERE id = ? FOR UPDATE', [$collection['id']]);
        $place($movies[1], 0);

        $deletion = $this->start(new DeleteLibraryCommand($library['public_id']));
        $this->assertWaitsAt('personal_movie_collections', $deletion);
        self::assertSame(1, $place($movies[0], 1));
        $this->writer->commit();

        $this->assertAllComplete($deletion);
        $this->assertGone('movies', $movies[0]['id']);
    }

    /** A mark of the series writes the marks of its episodes, and then the positions in their files. */
    public function testAMarkOfASeriesThatGoesInParts(): void
    {
        $library = $this->library('tv_show');
        $series = $this->insert('tv_series', ['library_id' => $library['id'], 'folder_path' => 'Matador', 'name' => 'Matador']);
        $season = $this->insert('tv_seasons', ['series_id' => $series['id'], 'season_number' => 1]);
        $files = [];
        foreach (range(1, 60) as $number) {
            $episode = $this->insert('tv_episodes', ['series_id' => $series['id'], 'season_id' => $season['id'], 'episode_number' => $number, 'name' => "Afsnit {$number}"]);
            $files[] = $video = $this->insert('videos', ['path' => "/media/matador/{$number}.mkv", 'hash' => bin2hex(random_bytes(8))]);
            $placement = $this->insert('video_placements', ['library_id' => $library['id'], 'video_id' => $video['id'], 'series_id' => $series['id'], 'relative_path' => "Matador/{$number}.mkv"]);
            $this->insert('video_placement_episode', ['placement_id' => $placement['id'], 'episode_id' => $episode['id']]);
            $this->insert('watched_marks', ['user_id' => $this->leaving['id'], 'episode_id' => $episode['id']]);
            $this->insert('resume_positions', ['user_id' => $this->leaving['id'], 'video_id' => $video['id'], 'origin_placement_id' => $placement['id'], 'origin_episode_id' => $episode['id']]);
        }
        $this->writer->beginTransaction();
        $this->writer->executeStatement('SELECT 1 FROM tv_series WHERE id = ? FOR UPDATE', [$series['id']]);
        $this->writer->executeStatement('DELETE FROM watched_marks WHERE user_id = ?', [$this->leaving['id']]);

        $deletion = $this->start(new DeleteLibraryCommand($library['public_id']));
        $this->assertWaitsAt('tv_series', $deletion);
        new ResumePositionRepository($this->writer)->clear(
            Uuid::fromString($this->leaving['id']),
            array_map(static fn (array $video): Uuid => Uuid::fromString($video['id']), $files),
            new DateTimeImmutable(),
        );
        $this->writer->commit();

        $this->assertAllComplete($deletion);
        $this->assertGone('tv_series', $series['id']);
    }

    /** @return iterable<string, array{string, \Closure(self, string, string): array<string, string>}> the type of the library, and what a position in a file names of a title that has the file */
    public static function titlesOfAFile(): iterable
    {
        $place = static fn (self $test, array $of, string $video): string => $test->insert('video_placements', $of + ['video_id' => $video, 'relative_path' => $video . '.mkv'])['id'];
        $movie = static fn (self $test, string $library): string => $test->movies($library, 1)[0]['id'];
        // Of one series, which goes in one part.
        $episode = static function (self $test, string $library): array {
            $series = $test->observer()->fetchOne('SELECT id FROM tv_series WHERE library_id = ?', [$library])
                ?: $test->insert('tv_series', ['library_id' => $library, 'folder_path' => 'Matador', 'name' => 'Matador'])['id'];
            $number = 1 + $test->observer()->fetchOne('SELECT count(*) FROM tv_seasons WHERE series_id = ?', [$series]);
            $season = $test->insert('tv_seasons', ['series_id' => $series, 'season_number' => $number]);

            return [$series, $test->insert('tv_episodes', ['series_id' => $series, 'season_id' => $season['id'], 'episode_number' => 1, 'name' => 'Afsnit 1'])['id']];
        };
        yield 'a movie' => ['movie', static fn (self $test, string $library): array => ['origin_movie_id' => $movie($test, $library)]];
        yield 'the place of a movie\'s file' => ['movie', static fn (self $test, string $library, string $video): array => ['origin_placement_id' => $place($test, ['library_id' => $library, 'movie_id' => $movie($test, $library)], $video)]];
        yield 'an episode' => ['tv_show', static fn (self $test, string $library): array => ['origin_episode_id' => $episode($test, $library)[1]]];
        yield 'the place of an episode\'s file' => ['tv_show', static function (self $test, string $library, string $video) use ($episode, $place): array {
            [$series, $of] = $episode($test, $library);
            $placement = $place($test, ['library_id' => $library, 'series_id' => $series], $video);
            $test->insert('video_placement_episode', ['placement_id' => $placement, 'episode_id' => $of]);

            return ['origin_placement_id' => $placement];
        }];
    }

    /**
     * The member watches the files as a title of another library, whose writers never take the titles that go.
     *
     * @param \Closure(self, string, string): array<string, string> $title
     */
    #[DataProvider('titlesOfAFile')]
    public function testThePositionsInFilesThatAnotherLibraryHasToo(string $type, \Closure $title): void
    {
        $library = $this->library($type);
        [$another] = $this->movies($this->library('movie')['id'], 1);
        $videos = array_map(fn (int $number): array => $this->insert('videos', ['path' => "/media/{$number}.mkv", 'hash' => bin2hex(random_bytes(8))]), [1, 2]);
        // The first title has the later file, so the cascade reaches the positions in the other order.
        foreach (array_reverse($videos) as $video) {
            $this->insert('resume_positions', ['user_id' => $this->leaving['id'], 'video_id' => $video['id'], ...$title($this, $library['id'], $video['id'])]);
            $this->insert('movie_video', ['movie_id' => $another['id'], 'video_id' => $video['id']]);
        }
        $positions = new ResumePositionRepository($this->writer);
        $clear = fn (array $video) => $positions->clear(Uuid::fromString($this->leaving['id']), [Uuid::fromString($video['id'])], new DateTimeImmutable());
        $this->writer->beginTransaction();
        $clear($videos[0]);

        $deletion = $this->start(new DeleteLibraryCommand($library['public_id']));
        $this->assertWaitsAt('resume_positions', $deletion);
        $clear($videos[1]);
        $this->writer->commit();

        $this->assertAllComplete($deletion);
        $this->assertGone('libraries', $library['id']);
    }

    /**
     * Two parties that end at once watched the same movie. Each history locks it for all of its members and then for each
     * one; in two modes that conflict, both would hold the first and wait for the other with the second.
     */
    public function testTwoHistoriesOfOneTitle(): void
    {
        $library = $this->library('movie');
        $video = $this->insert('videos', ['path' => '/media/babette.mkv', 'hash' => bin2hex(random_bytes(8))]);
        $movie = $this->watchableMovie($library['id'], $video['id'], $this->leaving, $this->staying);
        $this->hold('users', 'id = ?', $this->leaving['id']);
        $history = fn (array $member): array => $this->start(new RecordPartyHistoryCommand([Uuid::fromString($member['id'])], Uuid::fromString($video['id']), null, new DateTimeImmutable()));
        $first = $history($this->leaving);
        $this->assertWaitsAt('users', $first);

        $second = $history($this->staying);
        // It waits for the first one or passes it.
        BlockedLockWait::waitOrExit($this->observer(), $second, BlockedLockWait::heldByTest(...), 'the first history', self::CHILD_STARTUP_SECONDS);
        $this->gate->rollBack();

        $this->assertAllComplete($first, $second);
        self::assertSame(2, $this->observer()->fetchOne('SELECT count(*) FROM watched_marks WHERE movie_id = ?', [$movie]));
    }

    /**
     * One member sees the movie of the first library and has a position from the time when they saw that of the
     * second. The other sees only the second.
     */
    public function testTheHistoryOfAPartyWhoseFileTwoLibrariesHave(): void
    {
        $video = $this->insert('videos', ['path' => '/media/babette.mkv', 'hash' => bin2hex(random_bytes(8))]);
        [$first, $second] = array_map(function (array $member) use ($video): array {
            $library = $this->library('movie');

            return $library + ['movie' => $this->watchableMovie($library['id'], $video['id'], $member)];
        }, [$this->leaving, $this->staying]);
        $this->insert('resume_positions', ['user_id' => $this->leaving['id'], 'video_id' => $video['id'], 'origin_movie_id' => $second['movie'], 'reported_at' => 'yesterday']);
        $this->hold('users', 'id = ?', $this->staying['id']);
        $history = $this->start(new RecordPartyHistoryCommand(
            array_map(static fn (array $member): Uuid => Uuid::fromString($member['id']), [$this->leaving, $this->staying]),
            Uuid::fromString($video['id']),
            null,
            new DateTimeImmutable(),
        ));
        $this->assertWaitsAt('users', $history);

        $deletion = $this->start(new DeleteLibraryCommand($second['public_id']));
        $this->assertWaitsAt('movies', $deletion);
        $this->gate->rollBack();

        $this->assertAllComplete($history, $deletion);
        $this->assertGone('movies', $second['movie']);
        self::assertSame(
            [1, 0],
            [
                $this->observer()->fetchOne('SELECT count(*) FROM watched_marks WHERE movie_id = ?', [$first['movie']]),
                $this->observer()->fetchOne('SELECT count(*) FROM resume_positions WHERE video_id = ? AND position_seconds IS NOT NULL', [$video['id']]),
            ],
            'The first member watched it to its end.',
        );
    }
    /**
     * Commits a title and answers a table of members' rows that goes with it, and what such a row names.
     *
     * @return array{string, array<string, mixed>}
     */
    private function title(LibraryType $type, string $library): array
    {
        $in = ['library_id' => $library];

        return match ($type) {
            LibraryType::Music => ['song_loves', ['song_id' => $this->songs($library, 1)[0]['id']]],
            LibraryType::Movie => ['resume_positions', $this->lovedMovie($library)],
            LibraryType::TvShow => ['series_viewing_progress', ['series_id' => $this->insert('tv_series', $in + ['folder_path' => 'Matador', 'name' => 'Matador'])['id']]],
            LibraryType::Publication => ['page_marks', ['page' => 1, 'issue_id' => $this->insert('publication_issues', $in + ['publication_id' => $this->insert('publications', $in)['id']])['id']]],
            LibraryType::Book => ['book_marks', ['section' => 1, 'book_id' => $this->insert('books', $in + ['title' => 'Pelle Erobreren'])['id']]],
            LibraryType::Audiobook => ['listening_positions', ['audiobook_id' => $this->insert('audiobooks', $in + ['title' => 'Pelle Erobreren'])['id']]],
            LibraryType::Podcast => ['listening_positions', ['podcast_episode_id' => $this->insert('podcast_episodes', $in + [
                'show_id' => $this->insert('podcast_shows', $in)['id'], 'condition' => 'readable', 'hash' => 'hash', 'length_ms' => 1, 'date_source' => 'feed',
            ])['id']]],
        };
    }

    /**
     * A movie that the leaving member loves and keeps in a collection. The cascade of the account reaches the love
     * before the collection, and a part holds the collection when it comes to the love.
     *
     * @return array<string, mixed> what a position in its file names
     */
    private function lovedMovie(string $library): array
    {
        [$movie] = $this->movies($library, 1);
        $video = $this->insert('videos', ['path' => '/media/olsen-banden.mkv', 'hash' => bin2hex(random_bytes(8))]);
        $this->insert('movie_loves', ['movie_id' => $movie['id'], 'user_id' => $this->leaving['id']]);
        $collection = $this->insert('personal_movie_collections', ['user_id' => $this->leaving['id'], 'name' => 'Danske klassikere', 'revision' => 1]);
        $this->insert('personal_movie_collection_items', ['collection_id' => $collection['id'], 'movie_id' => $movie['id'], 'position' => 0]);

        return ['video_id' => $video['id'], 'origin_movie_id' => $movie['id']];
    }

    /**
     * Deletes the song, its album or its library.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startDeletion(string $table, string $song): array
    {
        $of = [
            'songs' => 'SELECT public_id FROM songs WHERE id = ?',
            'albums' => 'SELECT album.public_id FROM albums album JOIN songs song ON song.album_id = album.id WHERE song.id = ?',
            'libraries' => 'SELECT library.public_id FROM libraries library JOIN albums album ON album.library_id = library.id JOIN songs song ON song.album_id = album.id WHERE song.id = ?',
        ];
        $publicId = (string) $this->observer()->fetchOne($of[$table], [$song]);

        return $this->start(match ($table) {
            'songs' => new DeleteSongCommand($publicId),
            'albums' => new DeleteAlbumCommand($publicId),
            default => new DeleteLibraryCommand($publicId),
        });
    }

    /**
     * @param array{id: string, public_id: string} ...$members
     *
     * @return string the ID of a movie with the file, which is available and which the members see
     */
    private function watchableMovie(string $library, string $video, array ...$members): string
    {
        [$movie] = $this->movies($library, 1);
        $this->insert('video_placements', ['library_id' => $library, 'video_id' => $video, 'movie_id' => $movie['id'], 'relative_path' => 'babette.mkv']);
        $file = $this->observer()->fetchAssociative("SELECT library.path || '/babette.mkv' AS path, video.hash FROM libraries library, videos video WHERE library.id = ? AND video.id = ?", [$library, $video]) ?: [];
        $this->insert('library_file_index', $file + ['library_id' => $library, 'available' => 'true', 'extension' => 'mkv']);
        foreach ($members as $member) {
            $this->insert('user_library_access', ['library_id' => $library, 'user_id' => $member['id']]);
        }

        return $movie['id'];
    }

    /** @return list<array{id: string, public_id: string}> three songs that the host of a party sees */
    private function songsForTheParty(): array
    {
        $library = $this->library('music');
        $this->insert('user_library_access', ['library_id' => $library['id'], 'user_id' => $this->leaving['id']]);

        return $this->songs($library['id'], 3);
    }

    /**
     * @param array{process: resource, output: resource, application: string} $party
     * @param list<array{id: string, public_id: string}>                       $songs
     */
    private function assertTakesTheSongsInTheOrderOfADeletion(array $party, string $table, array $songs): void
    {
        $this->assertWaitsAt('songs', $party);
        $deletion = $this->startDeletion($table, $songs[0]['id']);
        $this->assertWaitsAt('songs', $deletion);
        $this->gate->rollBack();

        $this->assertAllComplete($party, $deletion);
        foreach ($songs as $song) {
            $this->assertGone('songs', $song['id']);
        }
    }

    /** @return list<array{id: string, public_id: string}> songs of one album, in the order of their IDs */
    private function songs(string $library, int $count): array
    {
        $album = $this->insert('albums', ['library_id' => $library, 'title' => 'Svantes viser', 'type' => 'album']);

        return array_map(fn (int $track): array => $this->insert('songs', ['album_id' => $album['id'], 'title' => "Vise {$track}", 'path' => "/media/svante/{$track}.flac", 'mime_type' => 'audio/flac']), range(1, $count));
    }

    /** @return list<array{id: string, public_id: string}> in the order of their IDs */
    private function movies(string $library, int $count): array
    {
        return array_map(fn (int $number): array => $this->insert('movies', ['library_id' => $library, 'title' => "Olsen-banden {$number}"]), range(1, $count));
    }

    private function assertGone(string $table, string $id): void
    {
        self::assertFalse($this->observer()->fetchOne("SELECT 1 FROM {$table} WHERE id = ?", [$id]), "The row of {$table} is gone.");
    }
}
