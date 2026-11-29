<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Library\Domain\Model\Library;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\Doctrine\Repository\LibraryRepository;
use App\Library\Infrastructure\Doctrine\Repository\VideoSidecarIndex;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Tools\SchemaTool;
use DoctrineMigrations\Version20261021120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;

final class LibraryFileIndexPersistenceTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const FOREIGN_KEY = 'fk_library_file_index_library_id';

    public function testVideoSidecarsAreScopedToTheExactFolderAndTheRootHasOnlyDirectFiles(): void
    {
        $library = $this->createLibrary();
        $libraryId = $library->getId();
        $root = $library->getPath()->toString();
        $index = new LibraryFileIndexRepository($this->manager);
        foreach (['movie.nfo', 'Été_1/season/episode.nfo', 'Été_1/removed.png', 'Été_1/main.mkv', 'Été_12/other.nfo'] as $relative) {
            $index->upsert($libraryId, $root . '/' . $relative, 'hash', 1, pathinfo($relative, PATHINFO_EXTENSION), 1);
        }
        $index->markUnavailableByPaths($libraryId, [$root . '/Été_1/removed.png']);
        $index->upsert($this->createLibrary()->getId(), $root . '/Été_1/foreign.nfo', 'hash', 1, 'nfo', 1);
        $sidecars = new VideoSidecarIndex($this->manager->getConnection(), new LibraryRepository($this->manager, new NativeClock()));

        self::assertSame([['path' => $root . '/movie.nfo', 'relativePath' => 'movie.nfo']], $sidecars->forFolder($libraryId, ''));
        self::assertSame([['path' => $root . '/Été_1/season/episode.nfo', 'relativePath' => 'Été_1/season/episode.nfo']], $sidecars->forFolder($libraryId, 'Été_1'));
    }

    public function testSubtitleIndexUsesExactDirectoryAndRefreshesAvailableHashes(): void
    {
        $library = $this->createLibrary();
        $id = $library->getId();
        $root = $library->getPath()->toString();
        $index = new LibraryFileIndexRepository($this->manager);
        foreach ([
            'Title.With.Dots.en.srt',
            'Title.With.Dots.forced.en.ass',
            'Title.With.Dots.sdh.en.vtt',
            'Title.With.Dots.nfo',
            'child/Title.With.Dots.en.srt',
        ] as $relative) {
            $index->upsert($id, $root . '/' . $relative, 'first', 1, pathinfo($relative, PATHINFO_EXTENSION), 1);
        }
        $index->upsert($this->createLibrary()->getId(), $root . '/Title.With.Dots.da.srt', 'foreign', 1, 'srt', 1);
        $sidecars = new VideoSidecarIndex($this->manager->getConnection(), new LibraryRepository($this->manager, new NativeClock()));
        $video = $root . '/Title.With.Dots.mkv';
        $rows = $sidecars->subtitlesForVideo($id, $video);
        self::assertSame([
            'Title.With.Dots.en.srt',
            'Title.With.Dots.forced.en.ass',
            'Title.With.Dots.sdh.en.vtt',
        ], array_column($rows, 'relativePath'));
        self::assertSame(['first', 'first', 'first'], array_column($rows, 'hash'));
        $index->upsert($id, $root . '/Title.With.Dots.en.srt', 'replacement', 2, 'srt', 2);
        $index->markUnavailableByPaths($id, [$root . '/Title.With.Dots.sdh.en.vtt']);
        $rows = $sidecars->subtitlesForVideo($id, $video);
        self::assertSame(['replacement', 'first'], array_column($rows, 'hash'));
        self::assertSame([], $sidecars->subtitlesForVideo($id, '/outside/Title.With.Dots.mkv'));
    }

    public function testRootNfosMatchOnlyLiteralCaseSensitiveMovieStems(): void
    {
        $library = $this->createLibrary();
        $id = $library->getId();
        $root = $library->getPath()->toString();
        $index = new LibraryFileIndexRepository($this->manager);
        $files = [
            'Zulu.nfo', 'Movie_100%[cut].NfO', 'movie_100%[cut].nfo', 'MovieX100 anything[cut].nfo',
            'Another.nfo', 'Movie_100%[cut].jpg', 'nested/Movie_100%[cut].nfo', 'Unavailable.nfo',
        ];
        foreach ($files as $path) {
            $index->upsert($id, $root . '/' . $path, 'hash', 1, pathinfo($path, PATHINFO_EXTENSION) |> strtolower(...), 1);
        }
        $index->markUnavailableByPaths($id, [$root . '/Unavailable.nfo']);
        $index->upsert($this->createLibrary()->getId(), $root . '/Foreign.nfo', 'hash', 1, 'nfo', 1);
        $sidecars = new VideoSidecarIndex($this->manager->getConnection(), new LibraryRepository($this->manager, new NativeClock()));

        self::assertSame([
            ['path' => $root . '/Movie_100%[cut].NfO', 'relativePath' => 'Movie_100%[cut].NfO'],
            ['path' => $root . '/Zulu.nfo', 'relativePath' => 'Zulu.nfo'],
        ], $sidecars->forRootNfoStems($id, ['Zulu', 'Movie_100%[cut]', 'Movie_100%[cut]', 'Unavailable', 'Foreign', 'nested/Movie_100%[cut]']));
        self::assertSame([], $sidecars->forRootNfoStems($id, []));
    }

    public function testAvailableHashReadsOmitUnavailableAndAbsentPathsAndScopeTheLibrary(): void
    {
        $library = $this->createLibrary();
        $other = $this->createLibrary();
        $repository = new LibraryFileIndexRepository($this->manager);
        $path = '/media/current.flac';
        $unavailable = '/media/unavailable.flac';
        $repository->upsert($library->getId(), $path, 'current', 1, 'flac', 1);
        $repository->upsert($other->getId(), $path, 'other-library', 1, 'flac', 1);
        $repository->upsert($library->getId(), $unavailable, 'unavailable', 1, 'flac', 1);
        $repository->markUnavailableByPaths($library->getId(), [$unavailable]);
        $paths = [$unavailable, '/media/absent.flac', $path, $path];

        self::assertSame([$path => 'current'], $repository->findAvailableHashesByPaths($library->getId(), $paths));
        self::assertSame([$path => 'current'], $repository->lockAvailableHashesByPathsForImport($library->getId(), $paths));
        self::assertSame([$path => 'other-library'], $repository->findAvailableHashesByPaths($other->getId(), $paths));
        self::assertSame([], $repository->findAvailableHashesByPaths($library->getId(), []));
        self::assertSame([], $repository->lockAvailableHashesByPathsForImport($library->getId(), []));
    }

    public function testDeclaredForeignKeyMatchesTheCatalog(): void
    {
        $expected = (new SchemaTool($this->manager))
            ->getSchemaFromMetadata($this->manager->getMetadataFactory()->getAllMetadata())
            ->getTable('library_file_index')
            ->getForeignKey(self::FOREIGN_KEY);
        $actual = $this->manager->getConnection()->createSchemaManager()
            ->introspectTable('library_file_index')
            ->getForeignKey(self::FOREIGN_KEY);

        foreach ([$expected, $actual] as $foreignKey) {
            self::assertSame(['library_id'], $foreignKey->getLocalColumns());
            self::assertSame('libraries', $foreignKey->getForeignTableName());
            self::assertSame(['id'], $foreignKey->getForeignColumns());
            self::assertSame('CASCADE', $foreignKey->onDelete());
        }
    }

    public function testSchemaComparisonIsCleanForTheFileIndex(): void
    {
        $this->assertSchemaComparisonIsClean(['library_file_index']);
    }

    public function testDeletingALibraryRemovesOnlyItsIndexRows(): void
    {
        $libraries = new LibraryRepository($this->manager, new NativeClock());
        $deleted = $this->createLibrary();
        $kept = $this->createLibrary();
        $this->index($deleted, '/media/u15/a.flac', '/media/u15/b.flac');
        $this->index($kept, '/media/u15/a.flac');
        $this->manager->clear();

        $libraries->delete($deleted);

        self::assertSame(0, $this->countIndexRows($deleted->getId()));
        self::assertSame(1, $this->countIndexRows($kept->getId()));
    }

    /**
     * A scan writes the index without a flush: a scan that relied on a later flush lost its rows,
     * and its next upsert of the same path inserted the path a second time.
     */
    public function testEachIndexWriteIsStoredWithoutAFlushAndAnUpsertUpdatesTheKnownPath(): void
    {
        $library = $this->createLibrary();
        $repository = new LibraryFileIndexRepository($this->manager);

        $repository->upsert($library->getId(), '/media/u15/a.flac', 'first', 1, 'flac', 10);
        self::assertSame(['/media/u15/a.flac' => 'first'], $repository->findAvailableIndexPathMapByLibrary($library->getId()));

        $repository->upsert($library->getId(), '/media/u15/a.flac', 'second', 2, 'flac', 20);
        self::assertSame(1, $this->countIndexRows($library->getId()));
        self::assertSame(
            ['hash' => 'second', 'size' => 2, 'modified_at' => 20],
            $this->manager->getConnection()->fetchAssociative(
                'SELECT hash, size, modified_at FROM library_file_index WHERE library_id = ?',
                [$library->getId()->toString()],
            ),
        );

        $repository->removeByPath($library->getId(), '/media/u15/a.flac');
        self::assertSame(0, $this->countIndexRows($library->getId()));
    }

    /** Video files pass 2 GiB, and file times pass January 2038; both fit and read back unchanged. */
    public function testIndexesAFileLargerThan2GibModifiedAfter2038(): void
    {
        $library = $this->createLibrary();
        $repository = new LibraryFileIndexRepository($this->manager);
        $size = 5 * 1024 ** 3;
        $modifiedAt = 4_102_444_800; // 2100-01-01T00:00:00Z

        $repository->upsert($library->getId(), '/media/u15/remux.mkv', 'hash', $size, 'mkv', $modifiedAt);

        self::assertSame(
            ['size' => $size, 'modified_at' => $modifiedAt],
            $this->manager->getConnection()->fetchAssociative(
                'SELECT size, modified_at FROM library_file_index WHERE library_id = ?',
                [$library->getId()->toString()],
            ),
        );
        $this->manager->clear();
        $entity = $this->manager->getRepository(LibraryFileIndexEntity::class)->findOneBy(['libraryId' => $library->getId()]);
        self::assertInstanceOf(LibraryFileIndexEntity::class, $entity);
        self::assertSame($size, $entity->getSize());
        self::assertSame($modifiedAt, $entity->getModifiedAt());
        self::assertSame(
            ['modified_at' => 'bigint', 'size' => 'bigint'],
            $this->manager->getConnection()->fetchAllKeyValue(
                "SELECT column_name, data_type FROM information_schema.columns
                 WHERE table_schema = 'public' AND table_name = 'library_file_index' AND column_name IN ('size', 'modified_at')
                 ORDER BY column_name",
            ),
        );
    }

    public function testIndexRowForAnUnknownLibraryIsRejected(): void
    {
        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->index(null, '/media/u15/orphan.flac');
    }

    public function testMissingObservationsRetainTheEntireIndexRowAndOnlyAffectTheOwningLibrary(): void
    {
        $library = $this->createLibrary();
        $other = $this->createLibrary();
        $path = '/media/u15/a.flac';
        $this->index($library, $path);
        $this->index($other, $path);
        $repository = new LibraryFileIndexRepository($this->manager);
        $connection = $this->manager->getConnection();
        $read = static fn (): array|false => $connection->fetchAssociative(
            'SELECT id, library_id, path, hash, size, extension, modified_at, discovered_at FROM library_file_index WHERE library_id = ?',
            [$library->getId()->toString()],
        );
        $original = $read();

        $repository->markUnavailableByPaths($library->getId(), [$path, $path, '/media/u15/unknown.flac']);
        $repository->markUnavailableByPaths($library->getId(), [$path]);

        self::assertSame($original, $read());
        self::assertSame([$path], $repository->findIndexedPathsByLibrary($library->getId()));
        self::assertSame([], $repository->findAvailableIndexPathMapByLibrary($library->getId()));
        self::assertSame([$path => false], $repository->findAvailabilityByPaths($library->getId(), [$path]));
        self::assertSame([$path => true], $repository->findAvailabilityByPaths($other->getId(), [$path]));
        $this->manager->clear();
        $entity = $this->manager->getRepository(LibraryFileIndexEntity::class)->findOneBy(['libraryId' => $library->getId()]);
        self::assertInstanceOf(LibraryFileIndexEntity::class, $entity);
        self::assertFalse($entity->isAvailable());
    }

    public function testAnUpsertRestoresAvailabilityWithoutReplacingTheIndexIdentity(): void
    {
        $library = $this->createLibrary();
        $path = '/media/u15/returned.flac';
        $this->index($library, $path);
        $repository = new LibraryFileIndexRepository($this->manager);
        $connection = $this->manager->getConnection();
        $id = $connection->fetchOne('SELECT id FROM library_file_index WHERE library_id = ?', [$library->getId()->toString()]);
        $repository->markUnavailableByPaths($library->getId(), [$path]);

        $repository->upsert($library->getId(), $path, 'returned', 50, 'flac', 20);

        self::assertSame($id, $connection->fetchOne('SELECT id FROM library_file_index WHERE library_id = ?', [$library->getId()->toString()]));
        self::assertSame([$path => true], $repository->findAvailabilityByPaths($library->getId(), [$path]));
        self::assertSame([$path => 'returned'], $repository->findAvailableIndexPathMapByLibrary($library->getId()));
        $this->manager->clear();
        $entity = $this->manager->find(LibraryFileIndexEntity::class, Uuid::fromString($id));
        self::assertInstanceOf(LibraryFileIndexEntity::class, $entity);
        self::assertTrue($entity->isAvailable());
    }

    public function testBatchAvailabilityIncludesUnknownPathsAndSeparatesLibraries(): void
    {
        $library = $this->createLibrary();
        $other = $this->createLibrary();
        $present = '/media/u15/present.flac';
        $missing = '/media/u15/missing.flac';
        $unknown = '/media/u15/unknown.flac';
        $this->index($library, $present, $missing);
        $this->index($other, $unknown);
        $repository = new LibraryFileIndexRepository($this->manager);
        $repository->markUnavailableByPaths($library->getId(), [$missing]);

        self::assertSame(
            [$present => true, $missing => false, $unknown => false],
            $repository->findAvailabilityByPaths($library->getId(), [$present, $missing, $unknown, $present]),
        );
        self::assertSame([], $repository->findAvailabilityByPaths($library->getId(), []));
        $repository->markUnavailableByPaths($library->getId(), []);
        self::assertSame(2, $this->countIndexRows($library->getId()));
    }

    public function testAvailabilityAndExplicitRemovalParticipateInTheCallersTransaction(): void
    {
        $library = $this->createLibrary();
        $path = '/media/u15/a.flac';
        $this->index($library, $path);
        $repository = new LibraryFileIndexRepository($this->manager);
        $connection = $this->manager->getConnection();
        $connection->createSavepoint('before_missing_observation');
        $repository->markUnavailableByPaths($library->getId(), [$path]);
        self::assertSame([$path => false], $repository->findAvailabilityByPaths($library->getId(), [$path]));

        $connection->rollbackSavepoint('before_missing_observation');

        self::assertSame([$path => true], $repository->findAvailabilityByPaths($library->getId(), [$path]));
        $connection->createSavepoint('before_explicit_removal');
        $repository->removeByPaths($library->getId(), [$path]);
        self::assertSame([], $repository->findIndexedPathsByLibrary($library->getId()));

        $connection->rollbackSavepoint('before_explicit_removal');

        self::assertSame([$path], $repository->findIndexedPathsByLibrary($library->getId()));
        self::assertSame([$path => true], $repository->findAvailabilityByPaths($library->getId(), [$path]));
    }

    public function testAvailabilityDefaultsToTrueForPreviouslyIndexedFiles(): void
    {
        $column = $this->manager->getConnection()->createSchemaManager()->introspectTable('library_file_index')->getColumn('available');
        self::assertTrue($column->getNotnull());
        self::assertSame(true, $column->getDefault());
    }

    public function testAvailabilityMigrationRetainsExistingRowsAndMarksThemAvailable(): void
    {
        $library = $this->createLibrary();
        $path = '/media/u15/before-migration.flac';
        $this->index($library, $path);
        $connection = $this->manager->getConnection();
        $connection->executeStatement('ALTER TABLE library_file_index DROP COLUMN available');
        $read = static fn (): array|false => $connection->fetchAssociative(
            'SELECT * FROM library_file_index WHERE library_id = ?',
            [$library->getId()->toString()],
        );
        $before = $read();
        self::assertIsArray($before);
        require_once dirname(__DIR__, 2) . '/migrations/Version20261021120000.php';
        $migration = new Version20261021120000($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }

        self::assertSame($before + ['available' => true], $read());
        $this->assertSchemaComparisonIsClean(['library_file_index']);
    }

    public function testAvailabilityReadsAndUpdatesSpanMoreThanOneStatementBatch(): void
    {
        $library = $this->createLibrary();
        $connection = $this->manager->getConnection();
        $connection->executeStatement(
            "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at)
             SELECT gen_random_uuid(), :library_id, '/media/u15/batch-' || n || '.flac', 'hash', 1, 'flac', 0, now()
             FROM generate_series(1, 1001) AS n",
            ['library_id' => $library->getId()->toString()],
        );
        $paths = array_map(static fn (int $number): string => '/media/u15/batch-' . $number . '.flac', range(1, 1001));
        $repository = new LibraryFileIndexRepository($this->manager);
        self::assertSame(array_fill_keys($paths, true), $repository->findAvailabilityByPaths($library->getId(), $paths));

        $repository->markUnavailableByPaths($library->getId(), [...$paths, $paths[0]]);

        self::assertSame(array_fill_keys($paths, false), $repository->findAvailabilityByPaths($library->getId(), $paths));
        self::assertSame(1001, $this->countIndexRows($library->getId()));
        self::assertCount(1001, $repository->findIndexedPathsByLibrary($library->getId()));
    }

    public function testTheUniquePathIndexAloneCoversLibraryLookups(): void
    {
        $connection = $this->manager->getConnection();
        $indexes = static fn (): array => $connection->fetchAllKeyValue(
            'SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = \'library_file_index\' ORDER BY indexname',
        );

        self::assertSame([
            'library_file_index_pkey' => 'CREATE UNIQUE INDEX library_file_index_pkey ON public.library_file_index USING btree (id)',
            'uniq_library_file_index_library_id_path' => 'CREATE UNIQUE INDEX uniq_library_file_index_library_id_path ON public.library_file_index USING btree (library_id, path)',
        ], $indexes());


    }

    private function createLibrary(): Library
    {
        $suffix = bin2hex(random_bytes(6));
        $library = Library::create(
            name: 'File index ' . $suffix,
            slug: new LibrarySlug('file-index-' . $suffix),
            path: new LibraryPath('/media/u15/' . $suffix),
            type: LibraryType::Music,
            filesystemType: FilesystemType::Local,
        );
        (new LibraryRepository($this->manager, new NativeClock()))->save($library);

        return $library;
    }

    /** A null library writes rows for a library ID that does not exist. */
    private function index(?Library $library, string ...$paths): void
    {
        $libraryId = $library?->getId() ?? Uuid::generate();
        $repository = new LibraryFileIndexRepository($this->manager);
        foreach ($paths as $path) {
            $repository->upsert($libraryId, $path, 'hash', 1, 'flac', 0);
        }
    }

    private function countIndexRows(Uuid $libraryId): int
    {
        return (int) $this->manager->getConnection()->fetchOne(
            'SELECT count(*) FROM library_file_index WHERE library_id = :library',
            ['library' => $libraryId->toString()],
        );
    }
}
