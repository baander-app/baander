<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Library\Application\CommandHandler\DeleteLibraryHandler;
use App\Catalog\Application\Command\Album\DeleteAlbumCommand;
use App\Catalog\Application\CommandHandler\Album\DeleteAlbumHandler;
use App\Library\Application\Command\DeleteLibraryCommand;
use App\Library\Application\Port\LibraryPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryClaimKind;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** A web worker deletes a large library and answers its other requests meanwhile, and members do not wait for all of it. */
final class LibraryDeletionTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private LibraryRepositoryInterface $libraries;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->libraries = self::getContainer()->get(LibraryRepositoryInterface::class);
        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
    }

    /** @return iterable<string, array{LibraryType, \Closure(self, string): mixed, string, list<int>}> how many of the rows are left after each part */
    public static function titles(): iterable
    {
        $count = '(SELECT count(*) FROM %s WHERE library_id = :library)';
        $songs = '(SELECT count(*) FROM songs song JOIN albums album ON album.id = song.album_id WHERE album.library_id = :library)';
        yield 'albums' => [LibraryType::Music, static fn (self $test, string $library) => $test->rows('albums', 60, ['library_id' => $library]), sprintf($count, 'albums'), [50, 30, 0]];
        yield 'albums of twelve songs' => [
            LibraryType::Music,
            static function (self $test, string $library): void {
                foreach ($test->rows('albums', 20, ['library_id' => $library]) as $album) {
                    $test->rows('songs', 12, ['album_id' => $album]);
                }
            },
            $songs . ' + ' . sprintf($count, 'albums'),
            [250, 234, 195, 117, 0],
        ];
        yield 'the songs of a very large album, and the album with the last ones' => [
            LibraryType::Music,
            static function (self $test, string $library): void {
                [$album] = $test->rows('albums', 1, ['library_id' => $library]);
                $test->rows('songs', 130, ['album_id' => $album]);
            },
            $songs . ' + ' . sprintf($count, 'albums'),
            [121, 101, 61, 0],
        ];
        yield 'movies' => [LibraryType::Movie, static fn (self $test, string $library) => $test->rows('movies', 60, ['library_id' => $library]), sprintf($count, 'movies'), [50, 30, 0]];
        yield 'the episodes of a long series, and the series with the last ones' => [
            LibraryType::TvShow,
            static function (self $test, string $library): void {
                [$series] = $test->rows('tv_series', 1, ['library_id' => $library]);
                $test->rows('tv_episodes', 120, ['series_id' => $series]);
            },
            '(SELECT count(*) FROM tv_episodes episode JOIN tv_series series ON series.id = episode.series_id WHERE series.library_id = :library) + ' . sprintf($count, 'tv_series'),
            [111, 91, 51, 0],
        ];
        yield 'the extras of a series, and the series with the last ones' => [
            LibraryType::TvShow,
            static function (self $test, string $library): void {
                [$series] = $test->rows('tv_series', 1, ['library_id' => $library]);
                $videos = $test->rows('videos', 60, []);
                foreach ($videos as $video) {
                    $test->rows('video_placements', 1, ['library_id' => $library, 'series_id' => $series, 'video_id' => $video, 'relative_path' => $video, 'extra_kind' => 'trailer']);
                }
            },
            sprintf($count, 'video_placements') . ' + ' . sprintf($count, 'tv_series'),
            [51, 31, 0],
        ];
        yield 'issues, and then their titles' => [
            LibraryType::Publication,
            static function (self $test, string $library): void {
                [$publication] = $test->rows('publications', 1, ['library_id' => $library]);
                $test->rows('publication_issues', 120, ['library_id' => $library, 'publication_id' => $publication]);
            },
            sprintf($count, 'publication_issues') . ' + ' . sprintf($count, 'publications'),
            [111, 91, 51, 1, 0],
        ];
        yield 'books' => [LibraryType::Book, static fn (self $test, string $library) => $test->rows('books', 30, ['library_id' => $library]), sprintf($count, 'books'), [20, 0]];
        yield 'audiobooks' => [LibraryType::Audiobook, static fn (self $test, string $library) => $test->rows('audiobooks', 30, ['library_id' => $library]), sprintf($count, 'audiobooks'), [20, 0]];
        yield 'podcast episodes, and then their shows' => [
            LibraryType::Podcast,
            static function (self $test, string $library): void {
                [$show] = $test->rows('podcast_shows', 1, ['library_id' => $library]);
                $test->rows('podcast_episodes', 120, ['library_id' => $library, 'show_id' => $show, 'condition' => 'awaited', 'date_source' => 'feed']);
            },
            sprintf($count, 'podcast_episodes') . ' + ' . sprintf($count, 'podcast_shows'),
            [111, 91, 51, 1, 0],
        ];
        yield 'pictures' => [LibraryType::Music, static fn (self $test, string $library) => $test->rows('images', 120, ['library_id' => $library]), sprintf($count, 'images'), [110, 90, 50, 0]];
        yield 'the file index' => [LibraryType::Music, static fn (self $test, string $library) => $test->rows('library_file_index', 1200, ['library_id' => $library]), sprintf($count, 'library_file_index'), [1190, 1170, 1130, 1050, 890, 570, 70, 0]];
    }

    /**
     * @param \Closure(self, string): mixed $fill
     * @param list<int>                     $expected
     */
    #[DataProvider('titles')]
    public function testTheTitlesGoInPartsWithAPauseAfterEach(LibraryType $type, \Closure $fill, string $query, array $expected): void
    {
        // The clock stands still, so each part is twice as large as the one before.
        self::mockTime();
        $library = $this->library('large', $type);
        $other = $this->library('other', $type);
        $fill($this, $library->getId()->toString());
        $fill($this, $other->getId()->toString());
        $count = fn (Library $of): int => (int) $this->connection->fetchOne('SELECT ' . $query, ['library' => $of->getId()->toString()]);
        $before = $count($other);
        $pauses = [];
        $this->pauseWith(static function () use (&$pauses, $count, $library): void {
            $pauses[] = $count($library);
        });

        self::getContainer()->get(DeleteLibraryHandler::class)(new DeleteLibraryCommand($library->getPublicId()->toString()));

        // A context without titles in the library pauses as well.
        $left = array_unique($pauses) |> (static fn (array $left): array => array_diff($left, [$before])) |> array_values(...);
        self::assertSame($expected, $left);
        self::assertNull($this->libraries->findByUuid($library->getId()));
        self::assertNotNull($this->libraries->findByUuid($other->getId()));
        self::assertSame($before, $count($other));
    }

    public function testAVeryLargeAlbumLosesMostOfItsSongsInParts(): void
    {
        self::mockTime();
        $library = $this->library('large');
        [$album, $other] = $this->rows('albums', 2, ['library_id' => $library->getId()->toString()]);
        $this->rows('songs', 130, ['album_id' => $album]);
        $this->rows('songs', 1, ['album_id' => $other]);
        $left = fn (): array => $this->connection->fetchNumeric('SELECT (SELECT count(*) FROM songs WHERE album_id = :album), (SELECT count(*) FROM albums WHERE id = :album)', ['album' => $album]) ?: [];
        $pauses = [];
        $this->pauseWith(static function () use (&$pauses, $left): void {
            $pauses[] = $left();
        });

        $publicId = (string) $this->connection->fetchOne('SELECT public_id FROM albums WHERE id = ?', [$album]);
        $result = self::getContainer()->get(DeleteAlbumHandler::class)(new DeleteAlbumCommand($publicId));

        self::assertSame([[120, 1], [100, 1]], $pauses);
        self::assertSame([0, 0], $left());
        self::assertSame(130, $result->deleted['songs']);
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM songs WHERE album_id = ?', [$other]));
    }

    public function testThePortOfOtherContextsDeletesInPartsToo(): void
    {
        $library = $this->library('large');
        $this->rows('albums', 30, ['library_id' => $library->getId()->toString()]);
        $pauses = 0;
        $this->pauseWith(static function () use (&$pauses): void {
            ++$pauses;
        });

        self::getContainer()->get(LibraryPortInterface::class)->delete($library);

        self::assertGreaterThan(2, $pauses);
        self::assertNull($this->libraries->findByUuid($library->getId()));
    }

    /** A scan would file the titles again, and an import add one that the last step then deletes with the library. */
    public function testAScanAndItsImportsStop(): void
    {
        $library = $this->library('large');
        $id = $library->getId();
        $this->rows('albums', 30, ['library_id' => $id->toString()]);
        $scan = new Uuid();
        self::assertTrue($this->libraries->claimScan($id, $scan, 900)->claimed);
        $seen = [];
        $this->pauseWith(function () use ($id, $scan, &$seen): void {
            $seen[] = $this->connection->transactional(fn (): array => [$this->libraries->liveClaimKindForImport($id), $this->libraries->renewScanClaimForWrite($id, $scan, 900)]);
        });

        self::getContainer()->get(LibraryPortInterface::class)->delete($library);

        self::assertGreaterThan(2, count($seen));
        self::assertSame([[LibraryClaimKind::Delete, false]], array_unique($seen, SORT_REGULAR));
        self::assertNull($this->libraries->findByUuid($id));
    }

    /** One statement takes longer than a deletion allows at first, and would never end within the same limit. */
    public function testALibraryOnASlowDatabaseIsDeleted(): void
    {
        $library = $this->library('large');
        $this->connection->executeStatement('CREATE FUNCTION slow_deletion() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM pg_sleep(1.2); RETURN OLD; END $$');
        $this->connection->executeStatement('CREATE TRIGGER slow_deletion BEFORE DELETE ON libraries FOR EACH ROW EXECUTE FUNCTION slow_deletion()');

        self::getContainer()->get(LibraryPortInterface::class)->delete($library);

        self::assertNull($this->libraries->findByUuid($library->getId()));
    }

    /** Its claim is live still, so a scan has to wait for its end, but not another deletion. */
    public function testALibraryWhoseDeletionDiedIsDeletedAgain(): void
    {
        $library = $this->library('large');
        self::assertTrue($this->libraries->claimDelete($library->getId(), new Uuid(), 900)->claimed);

        self::getContainer()->get(LibraryPortInterface::class)->delete($library);

        self::assertNull($this->libraries->findByUuid($library->getId()));
    }

    /** @return iterable<string, array{LibraryType, \Closure(self, string, list<string>): mixed}> gives titles of the library the videos */
    public static function titlesWithFiles(): iterable
    {
        $place = static fn (self $test, string $library, string $video, array $of): array => $test->rows('video_placements', 1, $of + ['library_id' => $library, 'video_id' => $video, 'relative_path' => $video]);
        yield 'movies' => [LibraryType::Movie, static function (self $test, string $library, array $videos) use ($place): void {
            foreach ($videos as $number => $video) {
                [$movie] = $test->rows('movies', 1, ['library_id' => $library]);
                $number % 2 === 0 ? $place($test, $library, $video, ['movie_id' => $movie]) : $test->rows('movie_video', 1, ['movie_id' => $movie, 'video_id' => $video]);
            }
        }];
        yield 'episodes, and an extra of their series' => [LibraryType::TvShow, static function (self $test, string $library, array $videos) use ($place): void {
            [$series] = $test->rows('tv_series', 1, ['library_id' => $library]);
            [$season] = $test->rows('tv_seasons', 1, ['series_id' => $series, 'season_number' => '1']);
            $place($test, $library, array_pop($videos), ['series_id' => $series, 'extra_kind' => 'trailer']);
            foreach ($videos as $number => $video) {
                [$episode] = $test->rows('tv_episodes', 1, ['series_id' => $series, 'season_id' => $season, 'episode_number' => (string) ($number + 1)]);
                [$placement] = $place($test, $library, $video, ['series_id' => $series]);
                $test->rows('video_placement_episode', 1, ['placement_id' => $placement, 'episode_id' => $episode]);
            }
        }];
    }

    /** @param \Closure(self, string, list<string>): mixed $fill */
    #[DataProvider('titlesWithFiles')]
    public function testVideosGoWithTheLastTitleThatHasThem(LibraryType $type, \Closure $fill): void
    {
        $library = $this->library('large', $type);
        $other = $this->library('other', $type);
        $videos = $this->rows('videos', 30, []);
        $fill($this, $library->getId()->toString(), $videos);
        $kept = [$videos[0], $videos[29]];
        $fill($this, $other->getId()->toString(), $kept);
        $this->pauseWith(static fn (): null => null);

        self::getContainer()->get(LibraryPortInterface::class)->delete($library);

        self::assertEqualsCanonicalizing($kept, $this->connection->fetchFirstColumn("SELECT id FROM videos WHERE id = ANY(CAST(? AS uuid[]))", ['{' . implode(',', $videos) . '}']));
    }

    /** @param \Closure(): void $pause */
    private function pauseWith(\Closure $pause): void
    {
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(static function (float $seconds) use ($pause): void {
            self::assertGreaterThan(0.0, $seconds);
            $pause();
        });
        self::getContainer()->set(SleeperInterface::class, $sleeper);
    }

    private function library(string $slug, LibraryType $type = LibraryType::Music): Library
    {
        $library = Library::create($slug, new LibrarySlug($slug), new LibraryPath('/storage/media/' . $slug), $type, FilesystemType::Local);
        $this->libraries->save($library);

        return $library;
    }

    /**
     * Stores rows with the values, and fills the other required columns.
     *
     * @param array<string, string> $values
     *
     * @return list<string> their IDs
     */
    private function rows(string $table, int $count, array $values): array
    {
        $fillings = ['uuid' => 'uuidv7()', 'timestamp with time zone' => 'now()', 'date' => 'current_date', 'jsonb' => "'[]'", 'boolean' => 'false', 'text' => 'md5(random()::text || number)'];
        $required = $this->connection->fetchAllKeyValue(
            'SELECT attname, format_type(atttypid, NULL) FROM pg_attribute WHERE attrelid = CAST(? AS regclass) AND attnum > 0 AND NOT attisdropped AND attnotnull AND NOT atthasdef',
            [$table],
        );
        $columns = array_map(static fn (string $type): string => $fillings[$type] ?? '0', $required);
        foreach ($values as $column => $value) {
            $columns[$column] = $this->connection->quote($value);
        }
        if (isset($columns['public_id'])) {
            $columns['public_id'] = 'substr(md5(random()::text), 1, 21)';
        }
        if (isset($columns['condition'])) {
            $columns['hash'] = "''";
        }

        return $this->connection->fetchFirstColumn(sprintf(
            'INSERT INTO %s (%s) SELECT %s FROM generate_series(1, %d) number RETURNING id',
            $table,
            implode(', ', array_keys($columns)),
            implode(', ', $columns),
            $count,
        ));
    }
}
