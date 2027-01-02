<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Catalog\Application\Command\Album\DeleteAlbumCommand;
use App\Catalog\Application\Command\Movie\DeleteMovieCommand;
use App\Catalog\Application\Command\Song\DeleteSongCommand;
use App\Library\Application\Command\DeleteLibraryCommand;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Command\EndPodcastSubscriptionCommand;
use App\SpokenAudio\Application\Message\ReadPodcastFeedMessage;
use App\Tests\Fixtures\Audio\TaggedAudioFixture;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Library\RacesTitleDeletion;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Fixtures\QuickPassword;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Baander\HttpClient\PublicDownload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * While a deletion holds everything that it locks, nobody waits who has nothing to do with the deleted titles or the
 * deleted account. Each request runs in the production kernel, whose session waits 100 milliseconds for a lock at most.
 */
final class MembersBesideDeletionsTest extends TestCase
{
    use RacesTitleDeletion {
        setUp as private setUpRace;
        tearDown as private tearDownRace;
    }

    private const string FEED = 'https://media.baander.app/havnesnak.xml';

    private User $member;
    private SignedDpopProof $key;
    private string $token;
    private string $folder;
    private PodcastPublisher $publisher;
    private int $turn = 0;

    /** @var array<string, array{id: string, public_id: string}> what the staying member has, none of which goes */
    private array $own = [];

    protected function setUp(): void
    {
        $this->setUpRace();
        $this->folder = sys_get_temp_dir() . '/baander-beside-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder);
        $this->publisher = new PodcastPublisher();
        $this->kernel->getContainer()->set(PublicDownload::class, $this->publisher->download());
        $this->observer()->executeStatement('UPDATE users SET password = ?, email_verified_at = now() WHERE id = ?', [QuickPassword::hash(self::PASSWORD), $this->staying['id']]);
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $this->member = $users->findByUuid(Uuid::fromString($this->staying['id'])) ?? self::fail('The member exists.');
        $this->own = $this->ownTitles();
        $this->signInAgain();
        $party = $this->request('POST', '/api/party/sessions/', ['kind' => 'jam', 'item' => ['type' => 'song', 'id' => $this->own['song']['public_id']]]);
        $this->succeeds('a party', $party);
        $this->own['party'] = $this->observer()->fetchAssociative('SELECT id, public_id FROM party_sessions WHERE host_user_id = ?', [$this->staying['id']]) ?: self::fail('The party exists.');
        $this->committed['party_sessions'][] = $this->own['party']['id'];
        $this->connection->executeStatement("SET lock_timeout = '100ms'");
    }

    protected function tearDown(): void
    {
        if (isset($this->folder)) {
            new Filesystem()->remove($this->folder);
        }
        $this->tearDownRace();
    }

    /** @return iterable<string, array{\Closure(self): object, int}> the command, and how many transactions it has at least */
    public static function deletions(): iterable
    {
        foreach (LibraryType::cases() as $type) {
            yield 'a library of the type ' . $type->value => [static function (self $test) use ($type): object {
                [$library] = $test->libraryWithATitle($type);

                return new DeleteLibraryCommand($library['public_id']);
            }, 4];
        }
        yield 'a movie' => [static fn (self $test): object => new DeleteMovieCommand($test->libraryWithATitle(LibraryType::Movie)[1]['movie']['public_id']), 1];
        yield 'an album' => [static fn (self $test): object => new DeleteAlbumCommand($test->libraryWithATitle(LibraryType::Music)[1]['album']['public_id']), 1];
        yield 'a song' => [static fn (self $test): object => new DeleteSongCommand($test->libraryWithATitle(LibraryType::Music)[1]['song']['public_id']), 1];
        yield 'the subscription to a podcast' => [static function (self $test): object {
            [$library, $titles] = $test->libraryWithATitle(LibraryType::Podcast);
            $test->observer()->executeStatement('UPDATE libraries SET kept = TRUE WHERE id = ?', [$library['id']]);
            $test->insert('podcast_feeds', ['show_id' => $titles['show']['id'], 'library_id' => $library['id'], 'address' => self::FEED, 'address_digest' => hash('sha256', self::FEED), 'added_by' => $test->leaving['id']]);

            return new EndPodcastSubscriptionCommand(Uuid::fromString($test->leaving['id']), LibraryReadScope::unrestricted(), PublicId::fromString($titles['show']['public_id']), isAdministrator: false);
        }, 3];
        yield 'an account' => [static function (self $test): object {
            foreach (LibraryType::cases() as $type) {
                $test->libraryWithATitle($type);
            }

            return new DeleteUserCommand($test->leaving['public_id']);
        }, 5];
    }

    /** @param \Closure(self): object $command */
    #[DataProvider('deletions')]
    public function testTheOtherMembersGoOn(\Closure $command, int $transactions): void
    {
        $gate = (string) random_int(1, PHP_INT_MAX);
        $this->gate->executeQuery('SELECT pg_advisory_lock(CAST(? AS bigint))', [$gate])->free();
        $deletion = $this->start($command($this), $gate);

        $stops = 0;
        while (BlockedLockWait::waitOrExit($this->observer(), $deletion, static fn (array $wait): bool => $wait['locktype'] === 'advisory', 'the gate') !== null) {
            ++$stops;
            $this->goOn();
            // The deletion waits in front, so it takes the lock first and keeps it until its commit.
            $this->gate->executeQuery('SELECT pg_advisory_unlock(CAST(? AS bigint))', [$gate])->free();
            $this->gate->executeQuery('SELECT pg_advisory_lock(CAST(? AS bigint))', [$gate])->free();
        }

        $this->assertAllComplete($deletion);
        self::assertGreaterThanOrEqual($transactions, $stops, $this->outputOf($deletion));
    }

    /** What a member does, and what the server does for the members, in other libraries. */
    private function goOn(): void
    {
        $this->signInAgain();
        $this->succeeds('a setting', $this->request('PUT', '/api/user/settings/language', ['value' => $this->turn % 2 === 0 ? 'da' : 'th']));
        $this->succeeds('progress', $this->request('POST', "/api/activity/videos/{$this->own['video']['public_id']}/progress", [
            'titleKind' => 'movie', 'titleId' => $this->own['movie']['public_id'], 'positionSeconds' => 60 + $this->turn, 'action' => 'progress', 'reportedAt' => gmdate(DATE_RFC3339),
        ]));
        $this->succeeds('a love', $this->request($this->turn % 2 === 0 ? 'DELETE' : 'PUT', "/api/user/movies/loved/{$this->own['movie']['public_id']}"));
        $this->succeeds('a play', $this->request('POST', '/api/activity/play', ['songId' => $this->own['song']['public_id']]));
        $this->succeeds('a playlist', $this->request('PATCH', "/api/playlists/{$this->own['playlist']['public_id']}", ['name' => "Svantes viser {$this->turn}"]));
        $this->succeeds('a song for the playlist', $this->request('POST', "/api/playlists/{$this->own['playlist']['public_id']}/songs", ['songId' => $this->own['song']['public_id']]));
        $this->succeeds('the queue of a party', $this->request('POST', "/api/party/sessions/{$this->own['party']['public_id']}/queue", [
            'requestId' => Uuid::v4()->toString(), 'item' => ['type' => 'song', 'id' => $this->own['song']['public_id']],
        ]));
        $this->readFeed();
        $this->importSong();
    }

    private function signInAgain(): void
    {
        ++$this->turn;
        $this->ip = sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
        $this->key = new SignedDpopProof();
        $session = $this->signIn($this->member, $this->key);
        $refreshed = $this->send('POST', '/api/auth/refresh', json: ['refreshToken' => $session['refreshToken']], headers: [
            'DPoP' => $this->key->createWithNonce('POST', self::ORIGIN . '/api/auth/refresh', $this->nonce()),
        ]);
        $this->succeeds('a refresh', $refreshed);
        $this->token = json_decode((string) $refreshed->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['accessToken'];
    }

    /** @param array<string, mixed>|null $json */
    private function request(string $method, string $path, ?array $json = null): Response
    {
        return $this->send($method, $path, $this->token, $this->key, $json);
    }

    private function succeeds(string $what, Response $response): void
    {
        self::assertTrue($response->isSuccessful(), "Turn {$this->turn}, {$what}: {$response->getStatusCode()} " . $response->getContent());
    }

    private function readFeed(): void
    {
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', ["nr-{$this->turn}" => ["Nr. {$this->turn}", $this->turn]]);
        $this->observer()->executeStatement("UPDATE podcast_feeds SET next_read_at = now() - INTERVAL '1 minute' WHERE show_id = ?", [$this->own['show']['id']]);
        $this->bus()->dispatch(new ReadPodcastFeedMessage($this->own['show']['id']), [new ReceivedStamp('async')]);
        self::assertSame($this->turn - 1, $this->observer()->fetchOne('SELECT count(*) FROM podcast_episodes WHERE show_id = ?', [$this->own['show']['id']]), 'The reading files an episode.');
    }

    private function importSong(): void
    {
        $path = "{$this->folder}/Vise {$this->turn}.flac";
        new TaggedAudioFixture(bin2hex(random_bytes(4)))->writeFlac($path, 0.5, [['TITLE', "Vise {$this->turn}"], ['ARTIST', 'Poul Dissing'], ['ALBUM', "Svantes viser {$this->turn}"]]);
        $hash = (string) hash_file('xxh3', $path);
        $library = $this->own['music'];
        $this->insert('library_file_index', ['library_id' => $library['id'], 'path' => $path, 'hash' => $hash, 'size' => filesize($path), 'extension' => 'flac', 'modified_at' => filemtime($path), 'available' => 'true']);
        $this->bus()->dispatch(
            new FilesDiscovered(Uuid::fromString($library['id']), 'music', $this->folder, [new DiscoveredFile($path, basename($path), 'flac', (int) filesize($path), (int) filemtime($path), $hash)]),
            [new ReceivedStamp('async')],
        );
        self::assertSame(1, $this->observer()->fetchOne('SELECT count(*) FROM songs WHERE path = ?', [$path]), 'The import stores the song.');
    }

    /** @return array<string, array{id: string, public_id: string}> */
    private function ownTitles(): array
    {
        $own = ['music' => $this->library('music'), 'films' => $this->library('movie'), 'podcasts' => $this->library('podcast')];
        $this->observer()->executeStatement('UPDATE libraries SET path = ? WHERE id = ?', [$this->folder, $own['music']['id']]);
        foreach ($own as $library) {
            $this->insert('user_library_access', ['library_id' => $library['id'], 'user_id' => $this->staying['id']]);
        }
        $album = $this->insert('albums', ['library_id' => $own['music']['id'], 'title' => 'Svantes viser', 'type' => 'album']);
        $own['song'] = $this->insert('songs', ['album_id' => $album['id'], 'title' => 'Lad mig blive', 'path' => "{$this->folder}/Lad mig blive.flac", 'mime_type' => 'audio/flac']);
        $own += $this->movie($own['films']['id']);
        $own['playlist'] = $this->insert('playlists', ['user_id' => $this->staying['id'], 'name' => 'Svantes viser']);
        $own['show'] = $this->insert('podcast_shows', ['library_id' => $own['podcasts']['id'], 'title' => 'Havnesnak']);
        $this->insert('podcast_feeds', ['show_id' => $own['show']['id'], 'library_id' => $own['podcasts']['id'], 'address' => self::FEED, 'address_digest' => hash('sha256', self::FEED), 'added_by' => $this->staying['id']]);

        return $own;
    }

    /** @return array{movie: array{id: string, public_id: string}, video: array{id: string, public_id: string}} a movie whose file is there */
    private function movie(string $library): array
    {
        $movie = $this->insert('movies', ['library_id' => $library, 'title' => 'Babettes gæstebud']);
        $hash = bin2hex(random_bytes(8));
        $video = $this->insert('videos', ['path' => "/media/{$hash}.mkv", 'hash' => $hash, 'duration' => 6000]);
        $this->insert('movie_video', ['movie_id' => $movie['id'], 'video_id' => $video['id']]);
        $this->insert('video_placements', ['library_id' => $library, 'video_id' => $video['id'], 'movie_id' => $movie['id'], 'relative_path' => "{$hash}.mkv"]);
        $path = $this->observer()->fetchOne('SELECT path FROM libraries WHERE id = ?', [$library]);
        $this->insert('library_file_index', ['library_id' => $library, 'path' => "{$path}/{$hash}.mkv", 'hash' => $hash, 'extension' => 'mkv', 'available' => 'true']);

        return ['movie' => $movie, 'video' => $video];
    }

    /**
     * A library with a title that both members have rows of, and that the leaving member keeps in lists and a party.
     *
     * @return array{array{id: string, public_id: string}, array<string, array{id: string, public_id: string}>}
     */
    private function libraryWithATitle(LibraryType $type): array
    {
        $library = $this->library($type->value);
        $in = ['library_id' => $library['id']];
        $this->insert('library_file_index', $in + ['path' => "/media/{$library['id']}", 'hash' => 'hash', 'extension' => 'x']);
        $this->insert('images', $in + ['path' => "images/{$library['id']}.webp", 'extension' => 'webp', 'mime_type' => 'image/webp']);
        $titles = match ($type) {
            LibraryType::Music => $this->album($in),
            LibraryType::Movie => $this->movie($library['id']),
            LibraryType::TvShow => ['series' => $this->insert('tv_series', $in + ['folder_path' => 'Matador', 'name' => 'Matador'])],
            LibraryType::Publication => ['issue' => $this->insert('publication_issues', $in + ['publication_id' => $this->insert('publications', $in)['id']])],
            LibraryType::Book => ['book' => $this->insert('books', $in + ['title' => 'Pelle Erobreren'])],
            LibraryType::Audiobook => ['audiobook' => $this->insert('audiobooks', $in + ['title' => 'Pelle Erobreren'])],
            LibraryType::Podcast => ['show' => $show = $this->insert('podcast_shows', $in), 'episode' => $this->insert('podcast_episodes', $in + [
                'show_id' => $show['id'], 'condition' => 'readable', 'hash' => 'hash', 'length_ms' => 1, 'date_source' => 'feed',
            ])],
        };
        $rows = match ($type) {
            LibraryType::Music => ['song_loves' => ['song_id' => $titles['song']['id']], 'album_loves' => ['album_id' => $titles['album']['id']]],
            LibraryType::Movie => ['resume_positions' => ['video_id' => $titles['video']['id'], 'origin_movie_id' => $titles['movie']['id']], 'movie_loves' => ['movie_id' => $titles['movie']['id']]],
            LibraryType::TvShow => ['series_viewing_progress' => ['series_id' => $titles['series']['id']]],
            LibraryType::Publication => ['page_marks' => ['page' => 1, 'issue_id' => $titles['issue']['id']]],
            LibraryType::Book => ['book_marks' => ['section' => 1, 'book_id' => $titles['book']['id']]],
            LibraryType::Audiobook => ['listening_positions' => ['audiobook_id' => $titles['audiobook']['id']]],
            LibraryType::Podcast => ['listening_positions' => ['podcast_episode_id' => $titles['episode']['id']]],
        };
        foreach ($rows + ['user_library_access' => ['library_id' => $library['id']]] as $table => $row) {
            foreach ([$this->leaving, $this->staying] as $member) {
                $this->insert($table, ['user_id' => $member['id']] + $row);
            }
        }
        if ($type === LibraryType::Movie) {
            $collection = $this->insert('personal_movie_collections', ['user_id' => $this->leaving['id'], 'name' => 'Danske klassikere', 'revision' => 1]);
            $this->insert('personal_movie_collection_items', ['collection_id' => $collection['id'], 'movie_id' => $titles['movie']['id'], 'position' => 0]);
            $party = $this->insert('party_sessions', ['host_user_id' => $this->leaving['id'], 'kind' => 'watch_party', 'play_state' => 'stopped']);
            $this->insert('party_participants', ['session_id' => $party['id'], 'user_id' => $this->leaving['id'], 'member_state' => 'following']);
            $this->insert('party_items', ['session_id' => $party['id'], 'media_kind' => 'video', 'video_id' => $titles['video']['id'], 'position' => 0, 'state' => 'queued']);
        }

        return [$library, $titles];
    }

    /**
     * @param array{library_id: string} $in
     *
     * @return array{album: array{id: string, public_id: string}, song: array{id: string, public_id: string}}
     */
    private function album(array $in): array
    {
        $album = $this->insert('albums', $in + ['title' => 'Svantes viser', 'type' => 'album']);
        $song = $this->insert('songs', ['album_id' => $album['id'], 'title' => 'Lad mig blive', 'path' => '/media/svante/1.flac', 'mime_type' => 'audio/flac']);
        $playlist = $this->insert('playlists', ['user_id' => $this->leaving['id'], 'name' => 'Svantes viser']);
        $this->insert('playlist_song', ['playlist_id' => $playlist['id'], 'song_id' => $song['id'], 'position' => 1]);

        return ['album' => $album, 'song' => $song];
    }
}
