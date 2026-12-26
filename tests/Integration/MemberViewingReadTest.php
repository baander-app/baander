<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Infrastructure\Doctrine\Query\ViewingHistoryReadQuery;
use App\Activity\Infrastructure\Doctrine\ViewingState;
use App\Catalog\Application\Port\EpisodeTimelineReadInterface;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Query\MemberViewingReadQuery;
use App\Catalog\Infrastructure\Doctrine\Query\VideoWorkAvailability;
use App\Catalog\Infrastructure\Doctrine\Repository\MovieRepository;
use App\Catalog\Infrastructure\Doctrine\Repository\TvCatalogRepository;
use App\Catalog\Infrastructure\Doctrine\Repository\VideoRepository;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Logging\Middleware;
use Psr\Log\AbstractLogger;
use Closure;
use Stringable;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MemberViewingReadTest extends TestCase
{
    private Connection $connection;
    private EntityManager $manager;
    private TvCatalogRepository $catalog;
    private VideoRepository $videos;
    private MemberViewingReadQuery $query;
    private string $schema;
    /** @var array<string,bool> */
    private array $available = [];
    private MockClock $clock;
    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to migrated disposable PostgreSQL.');
        }
        $this->schema = 'viewing_rows_' . bin2hex(random_bytes(8));
        $initial = ArtistImportIdentityRace::connect('public');
        $parameters = $initial->getParams();
        $configuration = new Configuration();
        $logger = new class($this->recordStatement(...)) extends AbstractLogger {
            public function __construct(private readonly Closure $capture) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (isset($context['sql']) && is_string($context['sql'])) {
                    ($this->capture)($context['sql']);
                }
            }
        };
        $configuration->setMiddlewares([...$initial->getConfiguration()->getMiddlewares(), new Middleware($logger)]);
        $initial->close();
        $this->connection = RecordedConnection::open($parameters, $configuration);
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach (['libraries', 'movies', 'movie_video', 'tv_series', 'tv_seasons', 'tv_episodes', 'videos', 'video_placements', 'video_placement_episode', 'watched_marks', 'resume_positions', 'series_viewing_progress'] as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->connection, $table);
        }
        $this->manager = ArtistImportIdentityRace::entityManager($this->connection);
        $this->catalog = new TvCatalogRepository($this->manager);
        $this->videos = new VideoRepository($this->manager);
        $availability = $this->createStub(VideoAvailabilityPortInterface::class);
        $availability->method('forVideos')->willReturnCallback(fn (): array => $this->available);
        $timeline = $this->createStub(EpisodeTimelineReadInterface::class);
        $timeline->method('forPlayback')->willReturnCallback(static fn ($episode, $video): array => [
            'episodePublicId' => $episode->toString(), 'videoPublicId' => $video->toString(),
            'fileHash' => 'current-revision', 'creditsStartMs' => null,
            'episodeStartMs' => null, 'episodeEndMs' => null, 'ranges' => [],
        ]);
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturn(30);
        $this->clock = new MockClock('2026-11-28T12:00:00Z');
        $this->query = new MemberViewingReadQuery(
            $this->connection, new ViewingHistoryReadQuery($this->connection), new ViewingState($this->manager),
            new VideoWorkAvailability($this->connection, $availability), $timeline, $settings, $this->clock, $availability,
        );
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testResumeKeepsExactEditionAndScopeAndFiltersBeforePaging(): void
    {
        $library = $this->library('movie');
        $movie = Movie::create($library->getId(), 'A movie');
        (new MovieRepository($this->manager))->save($movie);
        $first = $this->video('first');
        $second = $this->video('second');
        $firstPlacement = $this->place($library, $first, $movie);
        $secondPlacement = $this->place($library, $second, $movie);
        $member = Uuid::v7();
        $this->resume($member, $first, $firstPlacement, $movie, 240, '2026-11-27T12:00:00Z');
        $this->resume($member, $second, $secondPlacement, $movie, 1440, '2026-11-28T11:00:00Z');
        $scope = LibraryReadScope::restricted([$library->getId()]);
        $page = $this->query->continueWatching($member, $scope, 'movie', limit: 1);
        self::assertCount(1, $page['items']);
        self::assertSame($second->getPublicId()->toString(), $page['items'][0]['videoId']);
        self::assertSame(1440.0, $page['items'][0]['positionSeconds']);
        self::assertNull($page['nextOffset']);
        self::assertSame([], $this->query->continueWatching(Uuid::v7(), $scope)['items']);
        self::assertSame([], $this->query->continueWatching($member, LibraryReadScope::none())['items']);
        $this->available[$second->getId()->toString()] = false;
        self::assertSame($first->getPublicId()->toString(), $this->query->continueWatching($member, $scope)['items'][0]['videoId']);
    }

    public function testNextSkipsEarlierUnmarksSpecialsAndUnavailableEpisodesAndExpiresOnRead(): void
    {
        [$library, $series, $episodes, $videos] = $this->series();
        $member = Uuid::v7();
        $this->progress($member, $series, $episodes[1]);
        $this->watch($member, $episodes[1]);
        $this->available[$videos[2]->getId()->toString()] = false;
        $nextSeason = TvSeason::create($series->getId(), 2);
        $this->catalog->saveSeason($nextSeason);
        $this->catalog->flush();
        $this->connection->update('tv_episodes', ['season_id' => $nextSeason->getId()->toString()], ['id' => $episodes[3]->getId()->toString()]);
        $scope = LibraryReadScope::restricted([$library->getId()]);
        $page = $this->query->upNext($member, $scope);
        self::assertSame($episodes[3]->getPublicId()->toString(), $page['items'][0]['titleId']);
        self::assertSame('2026-12-28T11:00:00.000000Z', $page['expiresAt']);
        $this->connection->delete('watched_marks', ['user_id' => $member->toString(), 'episode_id' => $episodes[1]->getId()->toString()]);
        self::assertSame($episodes[1]->getPublicId()->toString(), $this->query->upNext($member, $scope)['items'][0]['titleId']);
        $this->clock->sleep(31 * 86400);
        self::assertSame([], $this->query->upNext($member, $scope)['items']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM series_viewing_progress'));
    }

    public function testExpiryPreservesTheFractionalCutoffInUtc(): void
    {
        [$library, $series, $episodes] = $this->series();
        $member = Uuid::v7();
        $this->progress($member, $series, $episodes[0]);
        $this->connection->update('series_viewing_progress', [
            'last_played_at' => '2026-10-29 13:00:00.000001+01:00',
            'completed_at' => '2026-10-29 13:00:00.000001+01:00',
        ], ['user_id' => $member->toString()]);
        $scope = LibraryReadScope::restricted([$library->getId()]);
        $page = $this->query->upNext($member, $scope);
        self::assertCount(1, $page['items']);
        self::assertSame('2026-10-29T12:00:00.000001Z', $page['items'][0]['lastPlayedAt']);
        self::assertSame('2026-11-28T12:00:00.000001Z', $page['expiresAt']);
        self::assertSame($page['expiresAt'], $page['items'][0]['expiresAt']);
        $this->clock->sleep(0.000001);
        self::assertSame([], $this->query->upNext($member, $scope)['items']);
    }

    public function testPositivePartialRewatchSuppressesSeriesUntilTheResumeIsCleared(): void
    {
        [$library, $series, $episodes, $videos] = $this->series();
        $member = Uuid::v7();
        $this->progress($member, $series, $episodes[1]);
        $this->watch($member, $episodes[0]);
        $this->watch($member, $episodes[1]);
        $placement = $this->catalog->findPlacement($library->getId(), $videos[0]->getId());
        self::assertNotNull($placement);
        $this->resume($member, $videos[0], $placement, $episodes[0], 12, '2026-11-28T11:30:00Z');
        $scope = LibraryReadScope::restricted([$library->getId()]);
        self::assertCount(1, $this->query->continueWatching($member, $scope)['items']);
        self::assertSame([], $this->query->upNext($member, $scope)['items']);
        $this->connection->update('resume_positions', ['position_seconds' => null], ['user_id' => $member->toString()]);
        self::assertSame($episodes[2]->getPublicId()->toString(), $this->query->upNext($member, $scope)['items'][0]['titleId']);
    }

    public function testResumeFilteringFillsPageAcrossHistoryBatches(): void
    {
        $library = $this->library('movie');
        $movie = Movie::create($library->getId(), 'Available edition');
        (new MovieRepository($this->manager))->save($movie);
        $member = Uuid::v7();
        for ($index = 0; $index < 101; ++$index) {
            $video = $this->video('unavailable-' . $index);
            $placement = $this->place($library, $video, $movie);
            $this->resume($member, $video, $placement, $movie, 20, '2026-11-28T11:00:00Z');
            $this->available[$video->getId()->toString()] = false;
        }
        $video = $this->video('available');
        $placement = $this->place($library, $video, $movie);
        $this->resume($member, $video, $placement, $movie, 40, '2026-11-27T11:00:00Z');
        $page = $this->query->continueWatching($member, LibraryReadScope::restricted([$library->getId()]), limit: 1);
        self::assertCount(1, $page['items']);
        self::assertSame($video->getPublicId()->toString(), $page['items'][0]['videoId']);
        self::assertNull($page['nextOffset']);
    }

    public function testEmptyResumeSuppressionDoesNotEnumerateLargeEpisodeCatalogs(): void
    {
        [$library, $series, $episodes] = $this->series();
        $member = Uuid::v7();
        $this->progress($member, $series, $episodes[0]);
        $scope = LibraryReadScope::restricted([$library->getId()]);
        $this->statements = [];
        self::assertCount(1, $this->query->upNext($member, $scope)['items']);
        self::assertSame(1, $this->resumeQueryCount());

        $this->connection->executeStatement(
            "INSERT INTO tv_episodes (id, public_id, series_id, season_id, name, episode_number) SELECT gen_random_uuid(), left(md5(n::text), 21), :series, :season, 'Provider episode ' || n, n FROM generate_series(5, 1004) n",
            ['series' => $series->getId()->toString(), 'season' => $episodes[0]->getSeasonId()?->toString()],
        );
        $this->statements = [];
        self::assertCount(1, $this->query->upNext($member, $scope)['items']);
        self::assertSame(1, $this->resumeQueryCount());
    }

    public function testOnlyAPlayableAttributedResumeSuppressesItsSeries(): void
    {
        [$library, $series, $episodes, $videos] = $this->series();
        $member = Uuid::v7();
        $this->progress($member, $series, $episodes[0]);
        $placement = $this->catalog->findPlacement($library->getId(), $videos[1]->getId());
        self::assertNotNull($placement);
        $this->resume($member, $videos[1], $placement, $episodes[1], 20, '2026-11-28T11:30:00Z');
        $scope = LibraryReadScope::restricted([$library->getId()]);
        self::assertSame([], $this->query->upNext($member, $scope)['items']);
        $this->available[$videos[1]->getId()->toString()] = false;
        self::assertCount(1, $this->query->upNext($member, $scope)['items']);
        $this->available[$videos[1]->getId()->toString()] = true;
        $this->connection->update('resume_positions', ['origin_placement_id' => null, 'origin_episode_id' => null], ['user_id' => $member->toString()]);
        self::assertCount(1, $this->query->upNext($member, $scope)['items']);
    }

    public function testAnAttributedSharedFileDoesNotSuppressAnotherLibrarySeries(): void
    {
        [$library, $series, $episodes, $videos] = $this->series();
        $otherLibrary = new LibraryEntity('Other TV', 'other-tv', '/tmp/baander.app/other-viewing', 'tv', 'local');
        $this->manager->persist($otherLibrary);
        $this->manager->flush();
        $otherSeries = TvSeries::create($otherLibrary->getId(), 'Other show', 'Other show');
        $this->catalog->saveSeries($otherSeries);
        $this->catalog->flush();
        $otherSeason = TvSeason::create($otherSeries->getId(), 1);
        $this->catalog->saveSeason($otherSeason);
        $this->catalog->flush();
        $otherEpisode = TvEpisode::create($otherSeries->getId(), $otherSeason->getId(), 1, 'Other episode');
        $this->catalog->saveEpisode($otherEpisode);
        $this->catalog->flush();
        $this->place($otherLibrary, $videos[1], $otherSeries, [$otherEpisode]);
        $member = Uuid::v7();
        $this->progress($member, $series, $episodes[0]);
        $this->progress($member, $otherSeries, $otherEpisode);
        $placement = $this->catalog->findPlacement($library->getId(), $videos[1]->getId());
        self::assertNotNull($placement);
        $this->resume($member, $videos[1], $placement, $episodes[1], 20, '2026-11-28T11:30:00Z');
        $scope = LibraryReadScope::restricted([$library->getId(), $otherLibrary->getId()]);
        $rows = $this->query->upNext($member, $scope)['items'];
        self::assertSame([$otherEpisode->getPublicId()->toString()], array_column($rows, 'titleId'));
        $this->connection->update('resume_positions', ['origin_placement_id' => null, 'origin_episode_id' => null], ['user_id' => $member->toString()]);
        self::assertCount(2, $this->query->upNext($member, $scope)['items']);
    }

    private function recordStatement(string $sql): void
    {
        $this->statements[] = $sql;
    }

    private function resumeQueryCount(): int
    {
        return count(array_filter($this->statements, static fn (string $sql): bool => str_contains($sql, 'FROM resume_positions') && str_starts_with($sql, 'SELECT video_id, origin_placement_id')));
    }

    public function testUnknownSharedBoundaryOffersOnlyTheFollowingFileAtPhysicalEnd(): void
    {
        [$library, $series, $episodes, $videos] = $this->series();
        $placement = $this->catalog->findPlacement($library->getId(), $videos[0]->getId());
        self::assertNotNull($placement);
        $placement->assignEpisodes([$episodes[0]->getId(), $episodes[1]->getId()]);
        $this->catalog->savePlacement($placement);
        $this->catalog->flush();
        $member = Uuid::v7();
        $info = $this->query->successor($member, $episodes[0]->getPublicId(), $videos[0]->getPublicId(), LibraryReadScope::restricted([$library->getId()]));
        self::assertNotNull($info);
        self::assertSame($videos[0]->getPublicId()->toString(), $info['successor']['videoId']);
        self::assertNull($info['successorStartSeconds']);
        self::assertSame($episodes[1]->getPublicId()->toString(), $info['fileEndSourceEpisodeId']);
        self::assertSame($episodes[2]->getPublicId()->toString(), $info['fileEndSuccessor']['titleId']);
        self::assertNull($this->query->successor($member, $episodes[0]->getPublicId(), $videos[0]->getPublicId(), LibraryReadScope::none()));
    }

    public function testFollowingEpisodesKeepSeriesOrderAndLeaveOutWhatTheFileBeforeThemPlays(): void
    {
        [$library, $series, $episodes, $videos] = $this->series();
        $double = $this->video('double');
        $this->place($library, $double, $series, [$episodes[1], $episodes[2]]);
        $scope = LibraryReadScope::restricted([$library->getId()]);
        $following = fn (TvEpisode $start, Video $playing, int $limit = 10): array => array_map(
            static fn (array $episode): array => [$episode['episodeId']->toString(), $episode['videoId']->toString()],
            $this->query->followingEpisodes($start->getPublicId(), $playing->getPublicId(), $scope, $limit),
        );
        $item = static fn (TvEpisode $episode, Video $video): array => [$episode->getPublicId()->toString(), $video->getPublicId()->toString()];

        self::assertSame(
            [$item($episodes[1], $videos[1]), $item($episodes[2], $videos[2]), $item($episodes[3], $videos[3])],
            $following($episodes[0], $videos[0]),
        );
        self::assertSame([$item($episodes[3], $videos[3])], $following($episodes[1], $double));
        $this->connection->update('tv_series', ['poster_url' => 'https://baander.app/poster.jpg'], ['id' => $series->getId()->toString()]);
        $this->connection->update('tv_episodes', ['still_url' => 'https://baander.app/still.jpg'], ['id' => $episodes[3]->getId()->toString()]);
        self::assertSame(
            ['https://baander.app/poster.jpg', 'https://baander.app/poster.jpg', 'https://baander.app/still.jpg'],
            array_column($this->query->followingEpisodes($episodes[0]->getPublicId(), $videos[0]->getPublicId(), $scope, 10), 'artwork'),
        );
        $this->available[$videos[1]->getId()->toString()] = false;
        self::assertSame([$item($episodes[1], $double), $item($episodes[3], $videos[3])], $following($episodes[0], $videos[0]));
        self::assertSame([$item($episodes[1], $double)], $following($episodes[0], $videos[0], 1));
        self::assertSame([], $this->query->followingEpisodes($episodes[0]->getPublicId(), $videos[0]->getPublicId(), LibraryReadScope::none(), 10));
    }

    private function library(string $type = 'tv'): LibraryEntity
    {
        $library = new LibraryEntity('TV', 'tv', '/tmp/baander.app/viewing', $type, 'local');
        $this->manager->persist($library);
        $this->manager->flush();
        return $library;
    }

    /** @return array{LibraryEntity,TvSeries,list<TvEpisode>,list<Video>} */
    private function series(): array
    {
        $library = $this->library();
        $series = TvSeries::create($library->getId(), 'Show', 'Show');
        $this->catalog->saveSeries($series);
        $this->catalog->flush();
        $season = TvSeason::create($series->getId(), 1);
        $this->catalog->saveSeason($season);
        $this->catalog->flush();
        $episodes = $videos = [];
        for ($number = 1; $number <= 4; ++$number) {
            $episode = TvEpisode::create($series->getId(), $season->getId(), $number, 'Episode ' . $number);
            $this->catalog->saveEpisode($episode);
            $this->catalog->flush();
            $video = $this->video('episode-' . $number);
            $this->place($library, $video, $series, [$episode]);
            $episodes[] = $episode;
            $videos[] = $video;
        }
        $specialSeason = TvSeason::create($series->getId(), 0);
        $this->catalog->saveSeason($specialSeason);
        $this->catalog->flush();
        $special = TvEpisode::create($series->getId(), $specialSeason->getId(), 1, 'Special');
        $this->catalog->saveEpisode($special);
        $this->catalog->flush();
        $this->place($library, $this->video('special'), $series, [$special]);
        return [$library, $series, $episodes, $videos];
    }

    private function video(string $hash): Video
    {
        $video = Video::create('/tmp/baander.app/' . $hash, $hash, duration: 2400);
        $this->videos->save($video);
        $this->available[$video->getId()->toString()] = true;
        return $video;
    }

    /** @param list<TvEpisode> $episodes */
    private function place(LibraryEntity $library, Video $video, Movie|TvSeries $owner, array $episodes = []): VideoPlacement
    {
        $placement = VideoPlacement::create($library->getId(), $video->getId(), $video->getHash() . '-' . Uuid::v7()->toString() . '.mkv', [], seriesId: $owner instanceof TvSeries ? $owner->getId() : null, movieId: $owner instanceof Movie ? $owner->getId() : null);
        if ($episodes !== []) {
            $placement->assignEpisodes(array_map(static fn (TvEpisode $episode): Uuid => $episode->getId(), $episodes));
        }
        $this->catalog->savePlacement($placement);
        $this->catalog->flush();
        return $placement;
    }

    private function resume(Uuid $member, Video $video, VideoPlacement $placement, Movie|TvEpisode $title, float $position, string $played): void
    {
        $this->connection->insert('resume_positions', [
            'id' => Uuid::v7()->toString(), 'user_id' => $member->toString(), 'video_id' => $video->getId()->toString(),
            'origin_placement_id' => $placement->getId()->toString(),
            'origin_episode_id' => $title instanceof TvEpisode ? $title->getId()->toString() : null,
            'origin_movie_id' => $title instanceof Movie ? $title->getId()->toString() : null,
            'position_seconds' => $position, 'reported_at' => $played, 'last_played_at' => $played,
        ]);
    }

    private function progress(Uuid $member, TvSeries $series, TvEpisode $episode): void
    {
        $this->connection->insert('series_viewing_progress', [
            'id' => Uuid::v7()->toString(), 'user_id' => $member->toString(), 'series_id' => $series->getId()->toString(),
            'last_played_at' => '2026-11-28T11:00:00Z', 'completed_episode_id' => $episode->getId()->toString(), 'completed_at' => '2026-11-28T11:00:00Z',
        ]);
    }

    private function watch(Uuid $member, TvEpisode $episode): void
    {
        $this->connection->insert('watched_marks', [
            'id' => Uuid::v7()->toString(), 'user_id' => $member->toString(), 'episode_id' => $episode->getId()->toString(), 'watched_at' => '2026-11-28T11:00:00Z',
        ]);
    }
}
