<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Recommendation\Application\Command\ExecuteRecommendationJobCommand;
use App\Recommendation\Application\Command\MeasureSongSoundsCommand;
use App\Recommendation\Application\CommandHandler\GenerateRecommendationsHandler;
use App\Recommendation\Application\DTO\SongToMeasure;
use App\Recommendation\Application\Message\MeasureSongSoundsMessage;
use App\Recommendation\Application\Port\ComparedSongsInterface;
use App\Recommendation\Application\Port\SongSoundStoreInterface;
use App\Recommendation\Application\Settings\RecommendationSettingDefinitions;
use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Recommendation\Domain\Sound\SoundMeasure;
use App\Recommendation\Infrastructure\Doctrine\SongSoundStore;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\FixtureSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Process\Process;

/**
 * Follows songs from their files to the recommendations: FFmpeg draws real audio, the measured sounds
 * are kept in PostgreSQL, and the generation run that ends the round compares them.
 */
final class SongSoundRecommendationsTest extends KernelTestCase
{
    /** A slow bass beat under a chord, written once without loss and once as MP3. */
    private const string BEAT = 'sine=f=70:r=44100,tremolo=f=2:d=0.9[bass];sine=f=440:r=44100,volume=0.3[tone];[bass][tone]amix=inputs=2';
    private const string HISS = 'anoisesrc=r=44100:c=white:a=0.5:s=7,highpass=f=3000';

    private string $directory;
    private string $schema;
    private string $searchPath;
    private string $library;

    /** @var array<string, string> the songs by file name */
    private array $songs = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-song-sounds-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        self::bootKernel();
        $connection = $this->connection();
        $this->searchPath = (string) $connection->fetchOne('SHOW search_path');
        $this->schema = FixtureSchema::take('song_sounds_test');
        $connection->executeStatement('SET search_path TO ' . $connection->quoteSingleIdentifier($this->schema) . ', public');
        $this->library($connection);
        $this->automatic(true);
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(SystemSettingStoreInterface::class)->delete(RecommendationSettingDefinitions::AUTO_GENERATE);
        $this->connection()->executeStatement('SET search_path TO ' . $this->searchPath);
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testSongsAreMeasuredFromTheirFilesAndSongsThatSoundAlikeAreSuggested(): void
    {
        $this->record('beat.flac', self::BEAT, 40);
        $this->record('beat again.mp3', self::BEAT, 40);
        $this->record('hiss.flac', self::HISS, 40);
        $this->record('hiss short.flac', self::HISS, 3);
        file_put_contents($this->directory . '/broken.flac', 'not really audio');
        $this->song('broken.flac', 40);
        $this->song('away.flac', 40);

        self::assertSame('measuring requested', $this->startMeasuring());
        $this->work();

        $sounds = $this->sounds();
        self::assertSame(['beat again.mp3', 'beat.flac', 'broken.flac', 'hiss short.flac', 'hiss.flac'], array_keys($sounds));
        self::assertNull($sounds['broken.flac']);
        self::assertNull($sounds['hiss short.flac']);
        self::assertCount(SoundMeasure::COUNT, $sounds['beat.flac'] ?? []);
        self::assertSame(['beat again.mp3' => ['beat.flac'], 'beat.flac' => ['beat again.mp3']], $this->suggestions());

        // The file that is away stays waiting, and nothing else is measured or generated again.
        $runs = $this->connection()->fetchOne('SELECT count(*) FROM recommendation_jobs');
        $this->startMeasuring();
        $this->work();
        self::assertSame($sounds, $this->sounds());
        self::assertSame($runs, $this->connection()->fetchOne('SELECT count(*) FROM recommendation_jobs'));

        // The broken file is replaced by a good one, and the drive comes back.
        $this->record('broken.flac', self::HISS, 40);
        $this->record('away.flac', self::BEAT, 40);
        $this->startMeasuring();
        $this->work();
        self::assertSame([
            'away.flac' => ['beat again.mp3', 'beat.flac'],
            'beat again.mp3' => ['away.flac', 'beat.flac'],
            'beat.flac' => ['away.flac', 'beat again.mp3'],
            'broken.flac' => ['hiss.flac'],
            'hiss.flac' => ['broken.flac'],
        ], $this->suggestions());
    }

    public function testNothingIsMeasuredWhileAutomaticRecommendationsAreOff(): void
    {
        $this->automatic(false);
        $this->record('beat.flac', self::BEAT, 15);

        self::assertSame(GenerateRecommendationsHandler::SKIPPED_AUTO_GENERATE_OFF, $this->startMeasuring());
        $this->work();

        self::assertSame([], $this->sounds());
    }

    /** FFmpeg may draw a little differently after an update. When this fails, raise SoundMeasure::VERSION. */
    public function testTheMeasureOfAKnownSoundIsTheOneItWasReleasedWith(): void
    {
        $this->record('beat.flac', self::BEAT, 40);
        $this->startMeasuring();
        $this->work();

        self::assertEqualsWithDelta(
            [1.691, -3.6829, 2.7217, 0.6214, 4.3337, 1.6169],
            array_slice($this->sounds()['beat.flac'] ?? [], 0, 6),
            0.1,
        );
    }

    public function testASongMeasuredWithAnotherVersionWaitsAgain(): void
    {
        $this->song('beat.flac', 40);
        $store = static::getContainer()->get(SongSoundStoreInterface::class);
        $store->keep($store->waiting(1, null, 10)[0], 1, null);

        self::assertSame([], $store->waiting(1, null, 10));
        self::assertSame([$this->songs['beat.flac']], array_column($store->waiting(2, null, 10), 'id'));
    }

    public function testASongPutOffWaitsForADayUnlessItsFileChanges(): void
    {
        $this->song('beat.flac', 40);
        $store = static::getContainer()->get(SongSoundStoreInterface::class);
        $store->putOff($store->waiting(1, null, 10)[0], 1);
        self::assertSame([], $store->waiting(1, null, 10));

        $this->connection()->executeStatement("UPDATE song_sounds SET retry_at = retry_at - interval '1 day'");
        self::assertCount(1, $store->waiting(1, null, 10));

        $store->putOff($store->waiting(1, null, 10)[0], 1);
        $this->connection()->executeStatement("UPDATE songs SET hash = 'changed'");
        $store->keep($store->waiting(1, null, 10)[0], 1, array_fill(0, SoundMeasure::COUNT, 0.5));
        self::assertSame([], $store->waiting(1, null, 10));
        self::assertNull($this->connection()->fetchOne('SELECT retry_at FROM song_sounds'));
    }

    public function testAnIncrementalRunTakesPlaysReportedLateAndSongsWithoutRelations(): void
    {
        foreach (['tagged.flac', 'related.flac', 'plain.flac', 'played.flac'] as $file) {
            $this->song($file, 40);
        }
        $connection = $this->connection();
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s.uP');
        $genre = Uuid::v7()->toString();
        $connection->insert('genres', ['id' => $genre, 'public_id' => new PublicId()->toString(), 'name' => 'Rock', 'slug' => 'rock', 'created_at' => $now, 'updated_at' => $now]);
        foreach (['tagged.flac', 'related.flac'] as $file) {
            $connection->insert('genre_song', ['id' => Uuid::v7()->toString(), 'genre_id' => $genre, 'song_id' => $this->songs[$file]]);
        }
        static::getContainer()->get(RecommendationRepositoryInterface::class)->insertUnlessStored(Recommendation::create('song', $this->songs['related.flac'], 'song', $this->songs['tagged.flac'], 1.0, name: 'genre'));
        $user = Uuid::v7()->toString();
        $connection->insert('users', ['id' => $user, 'public_id' => new PublicId()->toString(), 'name' => 'Listener', 'email' => 'listener@baander.app', 'password' => 'unused', 'roles' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        $connection->insert('media_activities', ['id' => Uuid::v7()->toString(), 'public_id' => new PublicId()->toString(), 'user_id' => $user, 'activity_type' => 'play', 'song_id' => $this->songs['played.flac'], 'play_count' => 1, 'last_played_at' => '2026-12-20 10:00:00+00', 'created_at' => $now, 'updated_at' => $now]);
        $songs = static::getContainer()->get(ComparedSongsInterface::class);
        $recently = new \DateTimeImmutable('-1 minute');

        self::assertSame([], $songs->changedSince($recently));
        self::assertSame([$this->songs['tagged.flac']], $songs->unrelated(SoundMeasure::VERSION));
        self::assertSame([$this->songs['played.flac']], $songs->playedSince($recently));
        self::assertSame([$this->songs['related.flac']], $songs->suggesting([$this->songs['tagged.flac']]));

        $store = static::getContainer()->get(SongSoundStoreInterface::class);
        $plain = array_find($store->waiting(SoundMeasure::VERSION, null, 10), fn (SongToMeasure $song): bool => $song->id === $this->songs['plain.flac']);
        self::assertNotNull($plain);
        $store->keep($plain, SoundMeasure::VERSION, array_fill(0, SoundMeasure::COUNT, 0.5));
        self::assertSame([$this->songs['plain.flac']], $songs->changedSince($recently));
        self::assertSame([$this->songs['tagged.flac'], $this->songs['plain.flac']], $songs->unrelated(SoundMeasure::VERSION));
    }

    public function testKeepingASoundWaitsForADeletionOfTheSongAndThenKeepsNothing(): void
    {
        [$deletion, $keeping] = [$this->connect(), $this->connect()];
        try {
            $this->library($deletion);
            $this->song('beat.flac', 40, $deletion);
            $song = new SongToMeasure($this->songs['beat.flac'], $this->library, $this->directory . '/beat.flac', 0, 40.0, 'hash');
            $this->keepFrom($keeping, $song);
            self::assertSame(1, (int) $keeping->fetchOne('SELECT count(*) FROM song_sounds'));
            $deletion->beginTransaction();
            $deletion->executeStatement('DELETE FROM songs WHERE id = ?', [$song->id]);
            $keeping->executeStatement("SET lock_timeout = '200ms'");
            try {
                $this->keepFrom($keeping, $song);
                self::fail('The deletion holds the song.');
            } catch (DriverException $timeout) {
                self::assertSame('55P03', $timeout->getSQLState());
                self::assertStringContainsString('in relation "songs"', $timeout->getMessage());
            }
            $deletion->commit();

            $this->keepFrom($keeping, $song);
            self::assertSame(0, (int) $keeping->fetchOne('SELECT count(*) FROM song_sounds'));
        } finally {
            $deletion->close();
            $keeping->close();
        }
    }

    private function keepFrom(Connection $connection, SongToMeasure $song): void
    {
        new SongSoundStore($connection)->keep($song, 1, array_fill(0, SoundMeasure::COUNT, 0.5));
    }

    /** Writes the sound to a file and its song to the catalog, or tells the catalog that the file changed. */
    private function record(string $file, string $sound, int $seconds): void
    {
        new Process([
            '/usr/bin/ffmpeg', '-nostdin', '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', $sound, '-t', (string) $seconds, $this->directory . '/' . $file,
        ])->mustRun();
        if (!isset($this->songs[$file])) {
            $this->song($file, $seconds);
        }
        $this->connection()->update('songs', ['hash' => (string) hash_file('xxh3', $this->directory . '/' . $file)], ['id' => $this->songs[$file]]);
    }

    private function library(Connection $connection): void
    {
        $this->library = Uuid::v7()->toString();
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s.uP');
        $connection->insert('libraries', ['id' => $this->library, 'public_id' => new PublicId()->toString(), 'slug' => 'sounds-' . bin2hex(random_bytes(4)), 'name' => 'Sounds', 'path' => $this->directory, 'type' => 'music', 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** Every song is on an album of its own. */
    private function song(string $file, int $seconds, ?Connection $connection = null): void
    {
        $connection ??= $this->connection();
        $now = new \DateTimeImmutable('-1 day')->format('Y-m-d H:i:s.uP');
        $album = Uuid::v7()->toString();
        $connection->insert('albums', ['id' => $album, 'public_id' => new PublicId()->toString(), 'library_id' => $this->library, 'title' => $file, 'type' => 'studio', 'locked_fields' => '{}', 'merged_from' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        $this->songs[$file] = Uuid::v7()->toString();
        $connection->insert('songs', ['id' => $this->songs[$file], 'public_id' => new PublicId()->toString(), 'album_id' => $album, 'path' => $this->directory . '/' . $file, 'hash' => 'unread', 'title' => $file, 'size' => 1000, 'mime_type' => 'audio/flac', 'length' => $seconds, 'stream_index' => 0, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function startMeasuring(): mixed
    {
        return static::getContainer()->get(MessageBusInterface::class)->dispatch(new MeasureSongSoundsCommand())->last(HandledStamp::class)?->getResult();
    }

    /** Handles the turns and the generation runs until none is queued. */
    private function work(): void
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        while (($sent = $transport->getSent()) !== []) {
            $transport->reset();
            foreach ($sent as $envelope) {
                if ($envelope->getMessage() instanceof MeasureSongSoundsMessage || $envelope->getMessage() instanceof ExecuteRecommendationJobCommand) {
                    static::getContainer()->get(MessageBusInterface::class)->dispatch($envelope->with(new ReceivedStamp('async')));
                }
            }
        }
    }

    /** @return array<string, list<float>|null> the kept sounds by file name */
    private function sounds(): array
    {
        return array_map(
            static fn (?string $sound): ?array => $sound === null ? null : json_decode($sound, true, flags: JSON_THROW_ON_ERROR),
            $this->connection()->fetchAllKeyValue('SELECT song.title, kept.sound FROM song_sounds kept JOIN songs song ON song.id = kept.song_id ORDER BY song.title COLLATE "C"'),
        );
    }

    /** @return array<string, list<string>> the songs suggested for their sound, by file name */
    private function suggestions(): array
    {
        $rows = $this->connection()->fetchAllNumeric(<<<'SQL'
            SELECT source.title, target.title
            FROM recommendations suggestion
            JOIN songs source ON CAST(source.id AS text) = suggestion.source_id
            JOIN songs target ON CAST(target.id AS text) = suggestion.target_id
            WHERE suggestion.name = 'content'
            ORDER BY source.title COLLATE "C", target.title COLLATE "C"
            SQL);
        $suggestions = [];
        foreach ($rows as [$source, $target]) {
            $suggestions[$source][] = $target;
        }

        return $suggestions;
    }

    private function automatic(bool $on): void
    {
        static::getContainer()->get(SystemSettingStoreInterface::class)->save([RecommendationSettingDefinitions::AUTO_GENERATE => $on]);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function connect(): Connection
    {
        $connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('OUTBOX_TEST_DATABASE_URL')));
        $connection->executeStatement('SET search_path TO ' . $connection->quoteSingleIdentifier($this->schema) . ', public');

        return $connection;
    }
}
