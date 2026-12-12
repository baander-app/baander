<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvEpisodeEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvSeasonEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvSeriesEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEpisodeEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\PartyItemCompleted;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What a party leaves in its members' history. The party is stored as a turn would leave it,
 * playing an item that ends a second before the test settles it, with its members joined
 * 30 seconds before then and following it unless a test says otherwise. Settling the party
 * records the item's completion in the outbox, and running the outbox relay, as the control
 * unit does, writes the history.
 */
final class PartyHistoryTest extends TestCase
{
    private const int EPISODE_SECONDS = 2400;
    private const int MOVIE_SECONDS = 7200;
    private const int SONG_SECONDS = 180;

    private string $rootPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rootPath = sys_get_temp_dir() . '/baander-party-history-' . bin2hex(random_bytes(8));
        new Filesystem()->mkdir($this->rootPath);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->rootPath);
        parent::tearDown();
    }

    public function testAnEpisodeThePartyPlaysToItsEndIsMarkedWatchedOnlyForFollowingMembersWhoCountItAndOwnIt(): void
    {
        [$library, $video, $episode] = $this->episode();
        $anna = $this->member($library);
        $ben = $this->member($library);
        $cleo = $this->createTestUser();
        $dana = $this->member($library);
        $eve = $this->member($library);
        $this->countPartyPlayback($ben, false);
        // Anna and Ben stopped episode 3 on their own, at 20:00 and at 10:00.
        $this->ownProgress($anna, $video, $episode, 1200.0);
        $this->ownProgress($ben, $video, $episode, 600.0);

        $party = $this->partyPlaying(PartyKind::WatchParty, MediaKind::Video, $video->getId(), self::EPISODE_SECONDS, $anna, [$ben, $cleo, $dana]);
        $this->stepOut($dana, $party);
        $this->joinAway($eve, $party);
        $this->settle($party);
        $this->relayOutbox();

        self::assertSame(1, $this->episodeMarks($anna, $episode));
        self::assertNull($this->position($anna, $video), 'Her own 20:00 is cleared, as a watched mark clears it.');
        self::assertSame(0, $this->episodeMarks($ben, $episode), 'Ben does not count party playback.');
        self::assertSame(600.0, $this->position($ben, $video));
        self::assertSame(0, $this->episodeMarks($cleo, $episode), 'The episode is in none of Cleo\'s own libraries.');
        self::assertSame(0, $this->episodeMarks($dana, $episode), 'Dana had stepped out.');
        self::assertSame(0, $this->episodeMarks($eve, $episode), 'Eve was away.');
        self::assertSame(1, $this->completions(), 'One item ended, once.');
    }

    public function testAMovieThePartyStopsAt50MinutesChangesNoResumePositionAndAStrayReportIsDropped(): void
    {
        [$library, $video, $movie] = $this->movie();
        $anna = $this->member($library);
        $ben = $this->member($library);
        $this->ownMovieProgress($anna, $video, $movie, 1200.0);

        $party = $this->partyPlaying(PartyKind::WatchParty, MediaKind::Video, $video->getId(), self::MOVIE_SECONDS, $anna, [$ben], playedSeconds: 3000);
        $stray = $this->progressReport($ben, $video, 'movie', $movie->getPublicId(), 3000.0, new DateTimeImmutable());
        self::assertSame(['recorded' => false], $stray, 'A party member\'s report for the party\'s current item is dropped.');
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EndPartySessionCommand($party, $anna->getId()));
        $this->relayOutbox();

        self::assertSame(1200.0, $this->position($anna, $video));
        self::assertFalse($this->hasPositionRow($ben, $video));
        self::assertSame(0, $this->movieMarks($anna, $movie) + $this->movieMarks($ben, $movie));
        self::assertSame(0, $this->completions());
    }

    public function testAJamSongThatPlaysToItsEndEntersTheListeningHistoryOfFollowingMembersWhoCountItAndOwnIt(): void
    {
        [$library, $song, $songPublicId] = $this->song();
        $anna = $this->member($library);
        $ben = $this->member($library);
        $cleo = $this->createTestUser();
        $this->countPartyPlayback($ben, false);

        $party = $this->partyPlaying(PartyKind::Jam, MediaKind::Song, $song, self::SONG_SECONDS, $anna, [$ben, $cleo]);
        $stray = $this->authenticatedRequest('POST', '/api/activity/play', $anna, ['songId' => $songPublicId->toString()]);
        self::assertSame(204, $stray->getStatusCode(), 'A play report for the jam\'s current song records nothing.');
        self::assertSame(0, $this->plays($anna, $song));
        $this->settle($party);
        $this->relayOutbox();

        self::assertSame(1, $this->plays($anna, $song));
        self::assertSame(0, $this->plays($ben, $song), 'Ben does not count party playback.');
        self::assertSame(0, $this->plays($cleo, $song), 'The song is in none of Cleo\'s own libraries.');
    }

    public function testARelayedCompletionThatIsReplayedWritesEachMarkAndPlayOnce(): void
    {
        [$library, $song] = $this->song();
        [$videoLibrary, $video, $episode] = $this->episode();
        $anna = $this->member($library);
        $this->grant($anna, $videoLibrary);

        $jam = $this->partyPlaying(PartyKind::Jam, MediaKind::Song, $song, self::SONG_SECONDS, $anna, []);
        $this->settle($jam);
        $this->relayOutbox();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EndPartySessionCommand($jam, $anna->getId()));
        $watchParty = $this->partyPlaying(PartyKind::WatchParty, MediaKind::Video, $video->getId(), self::EPISODE_SECONDS, $anna, []);
        $this->settle($watchParty);
        $this->relayOutbox();
        self::assertSame(1, $this->plays($anna, $song));
        self::assertSame(1, $this->episodeMarks($anna, $episode));

        // The relay lost its acknowledgements, so it delivers both completions again.
        self::assertSame(2, $this->connection()->executeStatement(
            'UPDATE domain_event_outbox SET relayed_at = NULL WHERE event_class = :class',
            ['class' => PartyItemCompleted::class],
        ));
        $this->relayOutbox();

        self::assertSame(1, $this->plays($anna, $song));
        self::assertSame(1, $this->episodeMarks($anna, $episode));
    }

    /**
     * Stores a party of the kind, hosted by the host, whose one item has played for the seconds
     * from its start, and whose members joined 30 seconds ago. By default the item ends a second
     * before now.
     *
     * @param list<User> $members the members besides the host
     */
    private function partyPlaying(PartyKind $kind, MediaKind $media, Uuid $mediaId, int $seconds, User $host, array $members, ?int $playedSeconds = null): Uuid
    {
        $container = self::getContainer();
        $sessions = $container->get(PartySessionPortInterface::class);
        $participants = $container->get(PartyMemberPortInterface::class);
        $now = $container->get(PartyTimelines::class)->now();
        $startedAt = $now->modify(sprintf('-%d seconds', $playedSeconds ?? $seconds + 1));

        $session = $sessions->createSession($host->getId(), $kind);
        $item = PartyItem::queue($session, $media, $mediaId, $host->getId(), 0);
        $container->get(PartyItemRepositoryInterface::class)->save($item);
        $session->cue($item, $startedAt);
        $session->play($startedAt, 0.0);
        $sessions->save($session);
        foreach ([$host, ...$members] as $member) {
            $participants->join($member->getId(), $session->getId(), $now->modify('-30 seconds'));
        }

        return $session->getId();
    }

    private function stepOut(User $member, Uuid $party): void
    {
        $participants = self::getContainer()->get(PartyMemberPortInterface::class);
        $participation = $participants->findByUserAndSession($member->getId(), $party) ?? self::fail('No participation.');
        $participation->stepOut();
        $participants->save($participation);
    }

    /** The member joined so long ago that their lease ran out before the item ended. */
    private function joinAway(User $member, Uuid $party): void
    {
        $container = self::getContainer();
        $now = $container->get(PartyTimelines::class)->now();
        $container->get(PartyMemberPortInterface::class)->join($member->getId(), $party, $now->modify('-100 seconds'));
    }

    private function settle(Uuid $party): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SettlePartyCommand($party));
    }

    private function relayOutbox(): void
    {
        self::getContainer()->get(RelayOutboxHandler::class)(new RelayOutboxCommand());
    }

    private function countPartyPlayback(User $user, bool $counted): void
    {
        $response = $this->authenticatedRequest('PUT', '/api/user/settings/party.count_in_history', $user, ['value' => $counted]);
        $this->assertJsonResponse($response, 200);
    }

    private function ownProgress(User $member, VideoEntity $video, TvEpisodeEntity $episode, float $position): void
    {
        $answer = $this->progressReport($member, $video, 'episode', $episode->publicId, $position, new DateTimeImmutable('-1 hour'));

        self::assertSame(['recorded' => true], $answer);
    }

    private function ownMovieProgress(User $member, VideoEntity $video, MovieEntity $movie, float $position): void
    {
        $answer = $this->progressReport($member, $video, 'movie', $movie->getPublicId(), $position, new DateTimeImmutable('-1 hour'));

        self::assertSame(['recorded' => true], $answer);
    }

    /** @return array<array-key, mixed> */
    private function progressReport(User $member, VideoEntity $video, string $kind, PublicId $title, float $position, DateTimeImmutable $reportedAt): array
    {
        $response = $this->authenticatedRequest('POST', '/api/activity/videos/' . $video->getPublicId() . '/progress', $member, [
            'titleKind' => $kind,
            'titleId' => $title->toString(),
            'positionSeconds' => $position,
            'action' => 'pause',
            'reportedAt' => $reportedAt->format('Y-m-d\TH:i:s.uP'),
        ]);

        return $this->assertJsonResponse($response, 200)['data'];
    }

    /** A user who may watch and hear what the library holds. */
    private function member(LibraryEntity $library): User
    {
        $user = $this->createTestUser();
        $this->grant($user, $library);

        return $user;
    }

    private function grant(User $user, LibraryEntity $library): void
    {
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());
    }

    /** @return array{LibraryEntity, VideoEntity, TvEpisodeEntity} episode 3 of a series, with its one file */
    private function episode(): array
    {
        $library = $this->videoLibrary('tv_show');
        $series = new TvSeriesEntity($library, TvSeries::create($library->getId(), 'Show', 'Show')->getState());
        $season = new TvSeasonEntity($series, TvSeason::create($series->id, 1)->getState());
        $episode = new TvEpisodeEntity($series, $season, TvEpisode::create($series->id, $season->id, 3, 'Episode 3')->getState());
        foreach ([$series, $season, $episode] as $entity) {
            $this->entityManager->persist($entity);
        }
        $video = $this->file($library, 'episode-3.mp4', self::EPISODE_SECONDS);
        $placement = VideoPlacement::create($library->getId(), $video->getId(), 'episode-3.mp4', [], seriesId: $series->id);
        $placement->assignEpisodes([$episode->id]);
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->series = $series;
        $entity->episodes->add(new VideoPlacementEpisodeEntity($entity, $episode, 0));
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        return [$library, $video, $episode];
    }

    /** @return array{LibraryEntity, VideoEntity, MovieEntity} */
    private function movie(): array
    {
        $library = $this->videoLibrary('movie');
        $movie = new MovieEntity(new PublicId(), $library, 'Party movie');
        $this->entityManager->persist($movie);
        $video = $this->file($library, 'movie.mkv', self::MOVIE_SECONDS);
        $placement = VideoPlacement::create($library->getId(), $video->getId(), 'movie.mkv', [], movieId: $movie->getId());
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->movie = $movie;
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        return [$library, $video, $movie];
    }

    private function videoLibrary(string $type): LibraryEntity
    {
        $library = new LibraryEntity('Party history', 'party-history-' . bin2hex(random_bytes(8)), $this->rootPath, $type, 'local');
        $this->entityManager->persist($library);

        return $library;
    }

    /** A file the library indexed, which the catalogue therefore counts as available. */
    private function file(LibraryEntity $library, string $relativePath, int $seconds): VideoEntity
    {
        $path = $this->rootPath . '/' . $relativePath;
        $contents = bin2hex(random_bytes(32));
        file_put_contents($path, $contents);
        $hash = hash_file('xxh3', $path);
        self::assertIsString($hash);
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration($seconds);
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $path, $hash, (int) filesize($path), pathinfo($path, PATHINFO_EXTENSION), (int) filemtime($path), new DateTimeImmutable());
        $this->entityManager->persist($video);
        $this->entityManager->persist($index);

        return $video;
    }

    /** @return array{LibraryEntity, Uuid, PublicId} a music library and a song in it, with the song's ID and public ID */
    private function song(): array
    {
        $library = new LibraryEntity('Party jam', 'party-jam-' . bin2hex(random_bytes(8)), $this->rootPath . '/music', 'music', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();
        $album = Uuid::v7();
        $song = Uuid::v7();
        $publicId = new PublicId();
        $now = new DateTimeImmutable()->format('Y-m-d H:i:s.uP');
        $this->connection()->executeStatement(
            'INSERT INTO albums (id, public_id, library_id, title, type, year, locked_fields, merged_from, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$album->toString(), new PublicId()->toString(), $library->getId()->toString(), 'Jam album', 'studio', 2026, '{}', '[]', $now, $now],
        );
        $this->connection()->executeStatement(
            'INSERT INTO songs (id, public_id, album_id, path, hash, title, size, mime_type, length, track, disc, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$song->toString(), $publicId->toString(), $album->toString(), 'jam.mp3', bin2hex(random_bytes(8)), 'Jam song', 1000, 'audio/mpeg', (float) self::SONG_SECONDS, 1, 1, $now, $now],
        );

        return [$library, $song, $publicId];
    }

    private function episodeMarks(User $member, TvEpisodeEntity $episode): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM watched_marks WHERE user_id = :user AND episode_id = :episode',
            ['user' => $member->getId()->toString(), 'episode' => $episode->id->toString()],
        );
    }

    private function movieMarks(User $member, MovieEntity $movie): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM watched_marks WHERE user_id = :user AND movie_id = :movie',
            ['user' => $member->getId()->toString(), 'movie' => $movie->getId()->toString()],
        );
    }

    private function position(User $member, VideoEntity $video): ?float
    {
        $value = $this->connection()->fetchOne(
            'SELECT position_seconds FROM resume_positions WHERE user_id = :user AND video_id = :video',
            ['user' => $member->getId()->toString(), 'video' => $video->getId()->toString()],
        );

        return $value === false || $value === null ? null : (float) $value;
    }

    private function hasPositionRow(User $member, VideoEntity $video): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM resume_positions WHERE user_id = :user AND video_id = :video',
            ['user' => $member->getId()->toString(), 'video' => $video->getId()->toString()],
        ) !== false;
    }

    /** The play count of the member's listening history entry for the song; 0 without one. */
    private function plays(User $member, Uuid $song): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COALESCE(SUM(play_count), 0) FROM media_activities WHERE user_id = :user AND song_id = :song',
            ['user' => $member->getId()->toString(), 'song' => $song->toString()],
        );
    }

    private function completions(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM domain_event_outbox WHERE event_class = :class',
            ['class' => PartyItemCompleted::class],
        );
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
