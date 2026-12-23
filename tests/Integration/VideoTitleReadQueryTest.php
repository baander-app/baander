<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Dto\VideoTitle;
use App\Catalog\Application\Dto\VideoTitleKind;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Domain\ValueObject\VideoName\ExtraKind;
use App\Catalog\Infrastructure\Doctrine\Query\VideoTitleReadQuery;
use App\Catalog\Infrastructure\Doctrine\Repository\MovieRepository;
use App\Catalog\Infrastructure\Doctrine\Repository\TvCatalogRepository;
use App\Catalog\Infrastructure\Doctrine\Repository\VideoRepository;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class VideoTitleReadQueryTest extends TestCase
{
    private Connection $connection;
    private EntityManager $manager;
    private TvCatalogRepository $catalog;
    private MovieRepository $movies;
    private VideoRepository $videos;
    private VideoTitleReadQuery $titles;
    private LibraryEntity $movieLibrary;
    private LibraryEntity $showLibrary;
    private TvSeries $series;
    private TvSeason $season;
    private LibraryReadScope $scope;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to migrated disposable PostgreSQL.');
        }
        $this->schema = 'video_title_' . bin2hex(random_bytes(8));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach (['libraries', 'videos', 'movies', 'movie_video', 'tv_series', 'tv_seasons', 'tv_episodes', 'video_placements', 'video_placement_episode', 'video_disc_titles'] as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->connection, $table);
        }
        $this->manager = ArtistImportIdentityRace::entityManager($this->connection);
        $this->catalog = new TvCatalogRepository($this->manager);
        $this->movies = new MovieRepository($this->manager);
        $this->videos = new VideoRepository($this->manager);
        $this->titles = new VideoTitleReadQuery($this->connection);
        $this->movieLibrary = $this->library('films', 'movie');
        $this->showLibrary = $this->library('shows', 'tv_show');
        $this->series = TvSeries::create($this->showLibrary->getId(), 'Orbit', 'Orbit');
        $this->catalog->saveSeries($this->series);
        $this->season = TvSeason::create($this->series->getId(), 1);
        $this->catalog->saveSeason($this->season);
        $this->catalog->flush();
        $this->scope = LibraryReadScope::restricted([$this->movieLibrary->getId(), $this->showLibrary->getId()]);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testAMovieTakesItsYearElseItsReleaseDatesYear(): void
    {
        $amelie = $this->placed($this->movieLibrary, $this->movie($this->movieLibrary, 'Amélie', 2001, '2002-02-08'));
        $metropolis = $this->placed($this->movieLibrary, $this->movie($this->movieLibrary, 'Metropolis', releaseDate: '1927-01-10'));
        $undated = $this->placed($this->movieLibrary, $this->movie($this->movieLibrary, 'Home reel'));

        self::assertSame(['Amélie', 2001, null, null, null], $this->named($amelie, $this->scope));
        self::assertSame(['Metropolis', 1927, null, null, null], $this->named($metropolis, $this->scope));
        self::assertSame(['Home reel', null, null, null, null], $this->named($undated, $this->scope));
    }

    public function testAnEpisodeTakesItsSeriesNumbersAndAirDatesYear(): void
    {
        $launch = $this->placed($this->showLibrary, $this->series, [$this->episode('Launch', 2, new DateTimeImmutable('2024-05-06'))]);
        $span = $this->placed($this->showLibrary, $this->series, [$this->episode('Undocking', 4), $this->episode('Docking', 3)]);
        $special = $this->placed($this->showLibrary, $this->series, [$this->episode('Mission log', null, absolute: 7)]);

        self::assertSame(['Launch', 2024, 'Orbit', 1, 2], $this->named($launch, $this->scope));
        self::assertSame(['Undocking', null, 'Orbit', 1, 4], $this->named($span, $this->scope));
        self::assertSame(['Mission log', null, 'Orbit', null, null], $this->named($special, $this->scope));
    }

    public function testAMovieWinsOverAnEpisodeOfTheSameVideo(): void
    {
        $shared = $this->video();
        $this->place($this->showLibrary, $shared, $this->series, [$this->episode('Pilot', 1)]);
        $this->place($this->movieLibrary, $shared, $this->movie($this->movieLibrary, 'Orbit: The Movie', 2025));
        $linked = $this->video();
        $this->place($this->showLibrary, $linked, $this->series, [$this->episode('Return', 2)]);
        $feature = $this->movie($this->movieLibrary, 'Orbit Returns', 2026);
        $feature->addVideo($linked->getId());
        $this->movies->save($feature);

        self::assertSame(['Orbit: The Movie', 2025, null, null, null], $this->named($shared, $this->scope));
        self::assertSame(['Orbit Returns', 2026, null, null, null], $this->named($linked, $this->scope));
        $showsOnly = LibraryReadScope::restricted([$this->showLibrary->getId()]);
        self::assertSame(['Pilot', null, 'Orbit', 1, 1], $this->named($shared, $showsOnly));
        self::assertSame(['Return', null, 'Orbit', 1, 2], $this->named($linked, $showsOnly));
    }

    public function testOnlyTheScopesLibrariesTitleAVideoAndAnUnrestrictedScopeReadsThemAll(): void
    {
        $other = $this->library('elsewhere', 'movie');
        $placed = $this->placed($other, $this->movie($other, 'Elsewhere', 2010));
        $linked = $this->video();
        $hidden = $this->movie($other, 'Hidden feature', 2011);
        $hidden->addVideo($linked->getId());
        $this->movies->save($hidden);

        self::assertNull($this->titles->titleOf($placed->getId(), $this->scope));
        self::assertNull($this->titles->titleOf($linked->getId(), $this->scope));
        self::assertNull($this->titles->titleOf($placed->getId(), LibraryReadScope::none()));
        self::assertSame(['Elsewhere', 2010, null, null, null], $this->named($placed, LibraryReadScope::restricted([$other->getId()])));
        self::assertSame(['Elsewhere', 2010, null, null, null], $this->named($placed, LibraryReadScope::unrestricted()));
        self::assertSame(['Hidden feature', 2011, null, null, null], $this->named($linked, LibraryReadScope::unrestricted()));
        self::assertNull($this->titles->titleOf(Uuid::v7(), LibraryReadScope::unrestricted()));
    }

    public function testAnExtraIsNamedByItsKindOrItsDiscTitleAfterItsMovieOrUnderItsSeries(): void
    {
        $amelie = $this->movie($this->movieLibrary, 'Amélie', 2001);
        $trailer = $this->placed($this->movieLibrary, $amelie, extra: ExtraKind::Trailer);
        $scenes = $this->placed($this->movieLibrary, $amelie, extra: ExtraKind::BehindTheScenes);
        $featurette = $this->placed($this->showLibrary, $this->series, extra: ExtraKind::Featurette);
        $menuTitle = $this->placed($this->movieLibrary, $amelie, extra: ExtraKind::Other);
        $this->connection->executeStatement(
            "INSERT INTO video_disc_titles (video_id, disc_backup_id, title_key, source_revision) VALUES (?, gen_random_uuid(), 'dvd:title:3', '0123456789abcdef')",
            [$menuTitle->getId()->toString()],
        );

        self::assertSame(['Amélie - Trailer', 2001, null, null, null], $this->named($trailer, $this->scope));
        self::assertSame(['Amélie - Behind the scenes', 2001, null, null, null], $this->named($scenes, $this->scope));
        self::assertSame(['Amélie - Title 3', 2001, null, null, null], $this->named($menuTitle, $this->scope));
        self::assertSame(['Featurette', null, 'Orbit', null, null], $this->named($featurette, $this->scope));
        self::assertNull($this->titles->titleOf($trailer->getId(), LibraryReadScope::restricted([$this->showLibrary->getId()])));
    }

    public function testATitleItselfWinsOverAnExtraOfTheSameVideo(): void
    {
        $shared = $this->video();
        $this->place($this->movieLibrary, $shared, $this->movie($this->movieLibrary, 'Box set', 1999), extra: ExtraKind::Other);
        $this->place($this->showLibrary, $shared, $this->series, [$this->episode('Pilot', 1)]);

        self::assertSame(['Pilot', null, 'Orbit', 1, 1], $this->named($shared, $this->scope));
        self::assertSame(['Box set - Other', 1999, null, null, null], $this->named($shared, LibraryReadScope::restricted([$this->movieLibrary->getId()])));
    }

    public function testManyVideosAreTitledAtOnceEachWithItsOwnIdFileDateAndPoster(): void
    {
        $amelie = $this->movie($this->movieLibrary, 'Amélie', releaseDate: '2001-04-25');
        $amelie->updateMetadata(posterUrl: '/api/images/amelie/file');
        $this->movies->save($amelie);
        $this->series->updateMetadata('Orbit', null, 'https://images.baander.app/orbit.jpg');
        $this->catalog->saveSeries($this->series);
        $launch = $this->episode('Launch', 2, new DateTimeImmutable('2024-05-06'));
        $film = $this->placed($this->movieLibrary, $amelie);
        $episode = $this->placed($this->showLibrary, $this->series, [$launch]);
        $trailer = $this->placed($this->movieLibrary, $amelie, extra: ExtraKind::Trailer);
        $untitled = $this->video();
        $placement = (string) $this->connection->fetchOne('SELECT public_id FROM video_placements WHERE video_id = ?', [$trailer->getId()->toString()]);
        $ids = array_map(static fn (Video $video): Uuid => $video->getId(), [$film, $episode, $trailer, $untitled]);

        self::assertEquals([
            $film->getId()->toString() => new VideoTitle(VideoTitleKind::Movie, $amelie->getPublicId(), 'Amélie', basename($film->getPath()), 2001, date: '2001-04-25', posterUrl: '/api/images/amelie/file'),
            $episode->getId()->toString() => new VideoTitle(VideoTitleKind::Episode, $launch->getPublicId(), 'Launch', basename($episode->getPath()), 2024, 'Orbit', 1, 2, '2024-05-06', 'https://images.baander.app/orbit.jpg'),
            $trailer->getId()->toString() => new VideoTitle(VideoTitleKind::Extra, PublicId::fromString($placement), 'Amélie - Trailer', basename($trailer->getPath()), 2001, date: '2001-04-25', posterUrl: '/api/images/amelie/file'),
        ], $this->titles->titlesOf($ids, $this->scope));
        self::assertEquals(
            [$film->getId()->toString() => $film->getPublicId(), $untitled->getId()->toString() => $untitled->getPublicId()],
            $this->titles->publicIdsOf([$film->getId(), $untitled->getId(), Uuid::v7()]),
        );
        self::assertSame([[], []], [$this->titles->titlesOf([], $this->scope), $this->titles->publicIdsOf([])]);
    }

    public function testARetiredEpisodeTitlesNothingAndYieldsToTheNextListedEpisode(): void
    {
        $retired = $this->episode('Lost pilot', 1);
        $alone = $this->placed($this->showLibrary, $this->series, [$retired]);
        $span = $this->placed($this->showLibrary, $this->series, [$retired, $this->episode('Pilot', 2)]);
        self::assertSame(['Lost pilot', null, 'Orbit', 1, 1], $this->named($alone, $this->scope));

        $retired->retire();
        $this->catalog->saveEpisode($retired);
        $this->catalog->flush();

        self::assertNull($this->titles->titleOf($alone->getId(), $this->scope));
        self::assertSame(['Pilot', null, 'Orbit', 1, 2], $this->named($span, $this->scope));
    }

    /** @return ?array{string, ?int, ?string, ?int, ?int} the title, its year, its series, and the season's and the episode's number */
    private function named(Video $video, LibraryReadScope $scope): ?array
    {
        $title = $this->titles->titleOf($video->getId(), $scope);

        return $title === null ? null : [$title->title, $title->year, $title->series, $title->seasonNumber, $title->episodeNumber];
    }

    private function library(string $name, string $type): LibraryEntity
    {
        $library = new LibraryEntity($name, $name, '/media/baander.app/' . $name, $type, 'local');
        $this->manager->persist($library);
        $this->manager->flush();

        return $library;
    }

    private function movie(LibraryEntity $library, string $title, ?int $year = null, ?string $releaseDate = null): Movie
    {
        $movie = Movie::create($library->getId(), $title, $year);
        $movie->updateMetadata(releaseDate: $releaseDate);
        $this->movies->save($movie);

        return $movie;
    }

    private function episode(string $name, ?int $number, ?DateTimeImmutable $airDate = null, ?int $absolute = null): TvEpisode
    {
        $episode = TvEpisode::create($this->series->getId(), $number === null ? null : $this->season->getId(), $number, $name, $absolute, $airDate);
        $this->catalog->saveEpisode($episode);
        $this->catalog->flush();

        return $episode;
    }

    private function video(): Video
    {
        $hash = bin2hex(random_bytes(8));
        $video = Video::create('/media/baander.app/videos/' . $hash . '.mkv', $hash);
        $this->videos->save($video);

        return $video;
    }

    /** @param list<TvEpisode> $episodes */
    private function placed(LibraryEntity $library, Movie|TvSeries $owner, array $episodes = [], ?ExtraKind $extra = null): Video
    {
        $video = $this->video();
        $this->place($library, $video, $owner, $episodes, $extra);

        return $video;
    }

    /** @param list<TvEpisode> $episodes */
    private function place(LibraryEntity $library, Video $video, Movie|TvSeries $owner, array $episodes = [], ?ExtraKind $extra = null): void
    {
        $placement = VideoPlacement::create(
            $library->getId(),
            $video->getId(),
            basename($video->getPath()),
            [],
            seriesId: $owner instanceof TvSeries ? $owner->getId() : null,
            movieId: $owner instanceof Movie ? $owner->getId() : null,
            extraKind: $extra,
        );
        if ($episodes !== []) {
            $placement->assignEpisodes(array_map(static fn (TvEpisode $episode): Uuid => $episode->getId(), $episodes));
        }
        $this->catalog->savePlacement($placement);
        $this->catalog->flush();
    }
}
