<?php

declare(strict_types=1);

namespace App\Tests\Functional\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\ActivityAnalyticsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/** What the members played of the same songs adds up once for each song, artist and member. */
final class ActivityAnalyticsTest extends TestCase
{
    private Connection $connection;
    private string $album;

    /** @var array<string, string> the songs by title */
    private array $songs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $library = Uuid::v7()->toString();
        $slug = 'music-' . bin2hex(random_bytes(6));
        $this->connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, sort_order, created_at, updated_at) VALUES (?, ?, 'Music', ?, ?, 'music', 0, now(), now())",
            [$library, new PublicId()->toString(), $slug, "/media/{$slug}"],
        );
        $this->album = Uuid::v7()->toString();
        $this->connection->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, 'Filmmelodier', 'album', now(), now())",
            [$this->album, new PublicId()->toString(), $library],
        );
        $artists = array_map($this->artist(...), ['Kai' => 'Kai Normann Andersen', 'Liva' => 'Liva Weel', 'Osvald' => 'Osvald Helmuth']);
        $this->song('Glemmer du', 200, $artists['Kai'], $artists['Liva']);
        $this->song('Den allersidste dans', 100, $artists['Kai']);
        $this->song('Ølhunden glammer', null, $artists['Osvald']);
        $this->song('Gå med i lunden', 300);
        $this->song('Aldrig spillet', 300, $artists['Osvald']);
        [$ghita, $ove, $silent] = [$this->createTestUser(name: 'Ghita Nørby'), $this->createTestUser(name: 'Ove Sprogøe'), $this->createTestUser(name: 'Dirch Passer')];
        foreach ([[$ghita, 'Glemmer du', 2], [$ove, 'Glemmer du', 3], [$ghita, 'Den allersidste dans', 1], [$ove, 'Ølhunden glammer', 4], [$ghita, 'Gå med i lunden', 1], [$silent, 'Glemmer du', 0]] as [$member, $song, $plays]) {
            $this->play($member->getId(), $this->songs[$song], $plays);
        }
        $this->play($silent->getId(), $this->songs['Aldrig spillet'], 50, '2025-01-01');
        // A song that left the library leaves its plays.
        $this->play($ove->getId(), null, 6);
    }

    public function testTheSummaryCountsSongsAndArtistsOnce(): void
    {
        self::assertSame(
            ['total_plays' => 17, 'unique_tracks' => 4, 'unique_artists' => 3, 'total_listening_time' => 5 * 200 + 100 + 300],
            $this->analytics()->getSummary(...$this->year()),
        );
    }

    public function testTheTopTracksHaveTheirNamesAndThoseWithTheSameNumberStandByTitle(): void
    {
        $tracks = [
            ['track_name' => 'Glemmer du', 'artist_name' => 'Kai Normann Andersen, Liva Weel', 'album_name' => 'Filmmelodier', 'play_count' => 5],
            ['track_name' => 'Ølhunden glammer', 'artist_name' => 'Osvald Helmuth', 'album_name' => 'Filmmelodier', 'play_count' => 4],
            ['track_name' => 'Den allersidste dans', 'artist_name' => 'Kai Normann Andersen', 'album_name' => 'Filmmelodier', 'play_count' => 1],
            ['track_name' => 'Gå med i lunden', 'artist_name' => null, 'album_name' => 'Filmmelodier', 'play_count' => 1],
        ];

        self::assertSame($tracks, $this->analytics()->getTopTracks(...$this->year()));
        self::assertSame(array_slice($tracks, 0, 3), $this->analytics()->getTopTracks(...[...$this->year(), 3]));
    }

    public function testTheTopArtistsCollectTheirSongs(): void
    {
        self::assertSame(
            [['artist_name' => 'Kai Normann Andersen', 'play_count' => 6], ['artist_name' => 'Liva Weel', 'play_count' => 5]],
            $this->analytics()->getTopArtists(...[...$this->year(), 2]),
        );
    }

    public function testTheEngagementIsTheMeanOfTheMembersWhoPlayed(): void
    {
        self::assertSame(
            ['active_users' => 2, 'avg_plays_per_user' => 8.5, 'avg_session_length' => 700.0],
            $this->analytics()->getEngagement(...$this->year()),
        );
    }

    public function testNothingPlayedIsNothing(): void
    {
        $empty = [new DateTimeImmutable('2020-01-01'), new DateTimeImmutable('2020-02-01')];

        self::assertSame(['total_plays' => 0, 'unique_tracks' => 0, 'unique_artists' => 0, 'total_listening_time' => 0], $this->analytics()->getSummary(...$empty));
        self::assertSame([], $this->analytics()->getTopTracks(...$empty));
        self::assertSame(['active_users' => 0, 'avg_plays_per_user' => 0.0, 'avg_session_length' => 0.0], $this->analytics()->getEngagement(...$empty));
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable} */
    private function year(): array
    {
        return [new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01')];
    }

    private function analytics(): ActivityAnalyticsPortInterface
    {
        return static::getContainer()->get(ActivityAnalyticsPortInterface::class);
    }

    /** @return array{string, string} the ID and the name */
    private function artist(string $name): array
    {
        $id = Uuid::v7()->toString();
        $this->connection->executeStatement('INSERT INTO artists (id, public_id, name, created_at, updated_at) VALUES (?, ?, ?, now(), now())', [$id, new PublicId()->toString(), $name]);

        return [$id, $name];
    }

    /** @param array{string, string} ...$artists */
    private function song(string $title, ?int $seconds, array ...$artists): void
    {
        $id = $this->songs[$title] = Uuid::v7()->toString();
        $this->connection->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, length, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 'audio/flac', ?, now(), now())",
            [$id, new PublicId()->toString(), $this->album, $title, "/media/{$id}.flac", $seconds],
        );
        foreach ($artists as [$artist, $name]) {
            $this->connection->executeStatement(
                "INSERT INTO artist_song (id, artist_id, song_id, role, credited_name) VALUES (gen_random_uuid(), ?, ?, 'primary', ?)",
                [$artist, $id, $name],
            );
        }
    }

    private function play(Uuid $member, ?string $song, int $plays, string $day = '2026-06-05'): void
    {
        $this->connection->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, play_count, last_played_at, created_at, updated_at) VALUES (gen_random_uuid(), ?, ?, 'song', ?, ?, ?, now(), now())",
            [new PublicId()->toString(), $member->toString(), $song, $plays, "{$day} 12:00:00+00"],
        );
    }
}
