<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Dto\VideoTitle;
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
        foreach (['libraries', 'videos', 'movies', 'movie_video', 'tv_series', 'tv_seasons', 'tv_episodes', 'video_placements', 'video_placement_episode'] as $table) {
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

        self::assertEquals(new VideoTitle('Amélie', 2001), $this->titles->titleOf($amelie->getId(), $this->scope));
        self::assertEquals(new VideoTitle('Metropolis', 1927), $this->titles->titleOf($metropolis->getId(), $this->scope));
        self::assertEquals(new VideoTitle('Home reel'), $this->titles->titleOf($undated->getId(), $this->scope));
    }

    public function testAnEpisodeTakesItsSeriesNumbersAndAirDatesYear(): void
    {
        $launch = $this->placed($this->showLibrary, $this->series, [$this->episode('Launch', 2, new DateTimeImmutable('2024-05-06'))]);
        $span = $this->placed($this->showLibrary, $this->series, [$this->episode('Undocking', 4), $this->episode('Docking', 3)]);
        $special = $this->placed($this->showLibrary, $this->series, [$this->episode('Mission log', null, absolute: 7)]);

        self::assertEquals(new VideoTitle('Launch', 2024, 'Orbit', 1, 2), $this->titles->titleOf($launch->getId(), $this->scope));
        self::assertEquals(new VideoTitle('Undocking', null, 'Orbit', 1, 4), $this->titles->titleOf($span->getId(), $this->scope));
        self::assertEquals(new VideoTitle('Mission log', null, 'Orbit'), $this->titles->titleOf($special->getId(), $this->scope));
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

        self::assertEquals(new VideoTitle('Orbit: The Movie', 2025), $this->titles->titleOf($shared->getId(), $this->scope));
        self::assertEquals(new VideoTitle('Orbit Returns', 2026), $this->titles->titleOf($linked->getId(), $this->scope));
        $showsOnly = LibraryReadScope::restricted([$this->showLibrary->getId()]);
        self::assertEquals(new VideoTitle('Pilot', null, 'Orbit', 1, 1), $this->titles->titleOf($shared->getId(), $showsOnly));
        self::assertEquals(new VideoTitle('Return', null, 'Orbit', 1, 2), $this->titles->titleOf($linked->getId(), $showsOnly));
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
        self::assertEquals(new VideoTitle('Elsewhere', 2010), $this->titles->titleOf($placed->getId(), LibraryReadScope::restricted([$other->getId()])));
        self::assertEquals(new VideoTitle('Elsewhere', 2010), $this->titles->titleOf($placed->getId(), LibraryReadScope::unrestricted()));
        self::assertEquals(new VideoTitle('Hidden feature', 2011), $this->titles->titleOf($linked->getId(), LibraryReadScope::unrestricted()));
        self::assertNull($this->titles->titleOf(Uuid::v7(), LibraryReadScope::unrestricted()));
    }

    public function testAnExtraTitlesNothing(): void
    {
        $amelie = $this->movie($this->movieLibrary, 'Amélie', 2001);
        $feature = $this->placed($this->movieLibrary, $amelie);
        $trailer = $this->placed($this->movieLibrary, $amelie, extra: ExtraKind::Trailer);
        $featurette = $this->placed($this->showLibrary, $this->series, extra: ExtraKind::Featurette);

        self::assertEquals(new VideoTitle('Amélie', 2001), $this->titles->titleOf($feature->getId(), LibraryReadScope::unrestricted()));
        self::assertNull($this->titles->titleOf($trailer->getId(), LibraryReadScope::unrestricted()));
        self::assertNull($this->titles->titleOf($featurette->getId(), LibraryReadScope::unrestricted()));
    }

    public function testARetiredEpisodeTitlesNothingAndYieldsToTheNextListedEpisode(): void
    {
        $retired = $this->episode('Lost pilot', 1);
        $alone = $this->placed($this->showLibrary, $this->series, [$retired]);
        $span = $this->placed($this->showLibrary, $this->series, [$retired, $this->episode('Pilot', 2)]);
        self::assertEquals(new VideoTitle('Lost pilot', null, 'Orbit', 1, 1), $this->titles->titleOf($alone->getId(), $this->scope));

        $retired->retire();
        $this->catalog->saveEpisode($retired);
        $this->catalog->flush();

        self::assertNull($this->titles->titleOf($alone->getId(), $this->scope));
        self::assertEquals(new VideoTitle('Pilot', null, 'Orbit', 1, 2), $this->titles->titleOf($span->getId(), $this->scope));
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
