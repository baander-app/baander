<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application;

use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\MovieScanner;
use App\Library\Application\MusicScanner;
use App\Library\Application\Port\DiscBackupObservationPortInterface;
use App\Library\Application\PublicationScanner;
use App\Library\Application\ScanResult;
use App\Library\Application\TvScanner;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Scanner\DirectoryScanner;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Transcode\Application\Port\DiscProbePortInterface;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/** Scans of real folders whose drive is not connected, fails, or leaves while the scan runs. */
final class DisconnectedDriveScanTest extends TestCase
{
    private const array EXTENSIONS = ['music' => 'flac', 'movie' => 'mkv', 'tv_show' => 'mkv', 'publication' => 'pdf'];

    private string $base;
    private string $root;
    private Filesystem $filesystem;
    /** @var array<string, string> path => hash of every available file */
    private array $available = [];
    /** @var list<string> paths known as unavailable */
    private array $unavailable = [];
    /** @var array<string, bool> relative path of a disc backup => present */
    private array $discs = [];
    /** @var list<array{candidates: list<string>, probed: list<string>, kept: list<string>}> */
    private array $reconciledDiscs = [];

    protected function setUp(): void
    {
        if (posix_getuid() === 0) {
            self::markTestSkipped('No folder is closed to root.');
        }
        $this->filesystem = new Filesystem();
        $this->base = sys_get_temp_dir() . '/baander-drive-' . (random_bytes(6) |> bin2hex(...));
        $this->root = $this->base . '/library';
        $this->filesystem->mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach ([$this->root, $this->root . '/drive'] as $folder) {
            if (is_dir($folder)) {
                chmod($folder, 0755);
            }
        }
        $this->filesystem->remove($this->base);
    }

    /** @return iterable<string, array{LibraryType, bool}> */
    public static function scans(): iterable
    {
        foreach ([LibraryType::Music, LibraryType::Movie, LibraryType::TvShow, LibraryType::Publication] as $type) {
            yield $type->value => [$type, false];
            yield $type->value . ', full rescan' => [$type, true];
        }
    }

    /** @return iterable<string, array{LibraryType, string, bool}> */
    public static function unusableRoots(): iterable
    {
        foreach ([LibraryType::Music, LibraryType::Movie, LibraryType::TvShow, LibraryType::Publication] as $type) {
            foreach (['missing', 'closed', 'hidden', 'empty'] as $root) {
                yield $type->value . ', ' . $root . ', known files' => [$type, $root, true];
                yield $type->value . ', ' . $root . ', new library' => [$type, $root, false];
            }
        }
    }

    #[DataProvider('unusableRoots')]
    public function testAScanFailsWhileTheLibrarysFolderCannotShowItsFiles(LibraryType $type, string $root, bool $known): void
    {
        $paths = $known ? [$this->known($type, 'Title/one'), $this->known($type, 'Title/two')] : [];
        if ($known || $root !== 'empty') {
            $this->file($type, 'Title/one');
        }
        match ($root) {
            'missing' => $this->filesystem->remove($this->root),
            'empty' => $this->filesystem->remove($this->root . '/Title'),
            'closed' => chmod($this->root, 0000),
            default => chmod($this->root, 0444),
        };

        if (!$known && $root === 'empty') {
            $result = $this->scan($type);
            self::assertSame([0, []], [$result->filesDiscovered, $result->unjudgedFolders]);

            return;
        }
        $this->expectRootFailure(fn (): ScanResult => $this->scan($type));
        self::assertSame($paths, array_keys($this->available));
    }

    public function testAnEmptyFolderFailsTheScanAlsoWhenEveryKnownFileIsUnavailableAlready(): void
    {
        $this->unavailable = [$this->root . '/Title/one.flac'];

        $this->expectRootFailure(fn (): ScanResult => $this->scan(LibraryType::Music));
    }

    #[DataProvider('scans')]
    public function testTheFilesOfADriveBelowTheLibraryKeepTheirStateAndItsFolderIsNamed(LibraryType $type, bool $rescan): void
    {
        $this->file($type, 'Title/one');
        $this->known($type, 'Title/one');
        $deleted = $this->known($type, 'Title/deleted');
        $onDrive = $this->known($type, 'drive/Title/one');
        mkdir($this->root . '/drive');

        $result = $this->scan($type, $rescan);

        self::assertSame([$this->root . '/drive'], $result->unjudgedFolders);
        self::assertSame(1, $result->filesProcessed);
        self::assertArrayHasKey($onDrive, $this->available);
        self::assertSame([$deleted], $this->unavailable);
    }

    #[DataProvider('scans')]
    public function testAFolderThatCannotBeReadIsSkippedAndNamedWithoutKnownFilesToo(LibraryType $type, bool $rescan): void
    {
        $this->file($type, 'Title/one');
        $this->file($type, 'drive/one');
        chmod($this->root . '/drive', 0000);

        $result = $this->scan($type, $rescan);

        self::assertSame([$this->root . '/drive'], $result->unjudgedFolders);
        self::assertSame(1, $result->filesProcessed);
    }

    #[DataProvider('scans')]
    public function testFilesAreGoneOnceAnEmptiedFolderHoldsAnyFile(LibraryType $type, bool $rescan): void
    {
        $gone = [$this->known($type, 'Title/one'), $this->known($type, 'drive/two')];
        file_put_contents($this->root . '/empty.txt', '');
        mkdir($this->root . '/drive');
        file_put_contents($this->root . '/drive/empty.txt', '');

        self::assertSame([], $this->scan($type, $rescan)->unjudgedFolders);
        self::assertSame($gone, $this->unavailable);
    }

    #[DataProvider('scans')]
    public function testADriveThatLeavesWhileTheScanReadsFilesHidesNothing(LibraryType $type, bool $rescan): void
    {
        // Each folder holds a known file and a new one, because the file system decides which comes first.
        $known = [$this->known($type, 'D/deleted')];
        foreach (['A', 'B', 'C'] as $folder) {
            $this->file($type, $folder . '/new');
            $this->file($type, $folder . '/known');
            $known[] = $this->known($type, $folder . '/known');
        }

        $this->expectRootFailure(fn (): ScanResult => $this->scan($type, $rescan, afterFirstFolder: function (): void {
            $this->filesystem->rename($this->root, $this->base . '/disconnected');
            mkdir($this->root);
        }));

        self::assertCount(5, $this->available, 'The scan stored the one folder it read before the drive left.');
        foreach ($known as $path) {
            self::assertArrayHasKey($path, $this->available);
        }
        self::assertSame([], $this->unavailable);
    }

    #[DataProvider('scans')]
    public function testADriveBelowTheLibraryThatLeavesWhileTheScanReadsFilesIsNamed(LibraryType $type, bool $rescan): void
    {
        $this->file($type, 'A/one');
        foreach (['one', 'two'] as $title) {
            $this->file($type, 'drive/' . $title . '/file');
            $this->known($type, 'drive/' . $title . '/file');
        }
        $known = array_keys($this->available);

        $result = $this->scan($type, $rescan, afterFirstFolder: function (): void {
            $this->filesystem->rename($this->root . '/drive', $this->base . '/disconnected');
            mkdir($this->root . '/drive');
        });

        self::assertSame([$this->root . '/drive'], $result->unjudgedFolders);
        self::assertSame($known, array_filter($known, fn (string $path): bool => isset($this->available[$path])));
        self::assertSame([], $this->unavailable);
    }

    /** @return iterable<string, array{LibraryType, string}> */
    public static function leftovers(): iterable
    {
        foreach ([LibraryType::Music, LibraryType::Movie, LibraryType::TvShow, LibraryType::Publication] as $type) {
            yield $type->value . ', a file manager\'s file' => [$type, '.directory'];
            yield $type->value . ', a new title of the size of a known one' => [$type, 'Download/new.' . self::EXTENSIONS[$type->value]];
            yield $type->value . ', the folder of a known title' => [$type, 'Title/cover.txt'];
        }
    }

    #[DataProvider('leftovers')]
    public function testAMountPointThatHoldsNothingKnownHidesNothingAndIndexesNothing(LibraryType $type, string $leftover): void
    {
        $known = [$this->known($type, 'Title/one'), $this->known($type, 'Title/two')];
        $this->filesystem->dumpFile($this->root . '/' . $leftover, 'left behind');

        foreach ([false, true, false] as $rescan) {
            $this->expectRootFailure(fn (): ScanResult => $this->scan($type, $rescan), sprintf(
                'None of the files that earlier scans found is in the folder %s. If its drive is not connected, connect it. '
                . 'If you removed or replaced all of them on purpose, put a file named empty.txt into the folder and scan again.',
                $this->root,
            ));
        }
        self::assertSame($known, array_keys($this->available));

        $this->filesystem->remove($this->root . '/' . $leftover);
        $this->file($type, 'Title/one');
        $this->file($type, 'Title/two');
        self::assertSame([], $this->scan($type)->unjudgedFolders);
        self::assertSame($known, array_keys($this->available));
    }

    /** A program that manages the collection writes these files again, wherever the folder leads by then. */
    #[TestWith([LibraryType::Movie, 'Heat/movie.nfo', 'Heat/movie.nfo'])]
    #[TestWith([LibraryType::TvShow, 'Dark/tvshow.nfo', 'Dark/tvshow.nfo'])]
    #[TestWith([LibraryType::Movie, 'Heat/poster.jpg', 'Heat (1995)/poster.jpg'])]
    #[TestWith([LibraryType::Movie, 'Heat/heat.en.srt', 'Heat/heat.en.srt'])]
    public function testAFileBesideTheTitlesDoesNotShowThatTheirDriveIsThere(LibraryType $type, string $known, string $written): void
    {
        $film = $this->known($type, 'Heat/heat');
        $this->filesystem->dumpFile($this->root . '/' . $written, 'the same content');
        $this->available[$this->root . '/' . $known] = hash('xxh3', 'the same content');

        try {
            $this->scan($type);
            self::fail('The scan must fail.');
        } catch (LibraryRootUnavailableException) {
            self::assertArrayHasKey($film, $this->available);
            self::assertSame([], $this->unavailable);
        }
    }

    #[DataProvider('scans')]
    public function testALibraryWhoseFilesWereAllReplacedIsScannedOnceItsOwnerSaysSo(LibraryType $type, bool $rescan): void
    {
        $old = $this->known($type, 'Old/one');
        $new = $this->file($type, 'New/one');
        try {
            $this->scan($type, $rescan);
            self::fail('The scan must fail.');
        } catch (LibraryRootUnavailableException) {
            self::assertSame([$old], array_keys($this->available));
        }

        file_put_contents($this->root . '/empty.txt', '');
        $this->scan($type, $rescan);

        self::assertSame([$new], array_keys($this->available));
        self::assertSame([$old], $this->unavailable);
    }

    #[DataProvider('scans')]
    public function testOneFileOfManyShowsThatTheOthersWereDeleted(LibraryType $type, bool $rescan): void
    {
        $this->file($type, 'Title/one');
        $kept = $this->known($type, 'Title/one');
        $deleted = array_map(fn (int $number): string => $this->known($type, 'Deleted/' . $number), range(1, 1200));

        self::assertSame([], $this->scan($type, $rescan)->unjudgedFolders);
        self::assertSame([$kept], array_keys($this->available));
        self::assertSame($deleted, $this->unavailable);
    }

    #[DataProvider('scans')]
    public function testARenamedCollectionIsRecognizedByItsContent(LibraryType $type, bool $rescan): void
    {
        $old = $this->root . '/Old name/one.' . self::EXTENSIONS[$type->value];
        $new = $this->file($type, 'New name/one');
        $this->available[$old] = (string) hash_file('xxh3', $new);

        $this->scan($type, $rescan);

        self::assertSame([$new], array_keys($this->available));
        self::assertSame([$old], $this->unavailable);
    }

    public function testAnAbandonedMountPointHidesNoDiscBackup(): void
    {
        file_put_contents($this->root . '/.directory', '');
        $this->discs = ['Heat.iso' => true, 'Absent.iso' => false];

        try {
            $this->scan(LibraryType::Movie);
            self::fail('The scan must fail.');
        } catch (LibraryRootUnavailableException) {
            self::assertSame([], $this->reconciledDiscs);
        }
    }

    /** The scan listed the empty mount point, and the drive came back before it judged the known files. */
    public function testAFileThatReturnsWhileTheScanRunsKeepsItsState(): void
    {
        $this->file(LibraryType::Music, 'A/one');
        $known = $this->known(LibraryType::Music, 'drive/one');
        mkdir($this->root . '/drive');

        $result = $this->scan(LibraryType::Music, afterFirstFolder: fn (): string => $this->file(LibraryType::Music, 'drive/one'));

        self::assertSame([], $result->unjudgedFolders);
        self::assertArrayHasKey($known, $this->available);
    }

    public function testAFileInAFolderThatBecameADiscBackupIsNoLongerATitle(): void
    {
        $this->disc('Heat/VIDEO_TS');
        $member = $this->file(LibraryType::Movie, 'Heat/VIDEO_TS/clip');
        $this->available[$member] = 'known';

        $this->scan(LibraryType::Movie);

        self::assertSame([$member], $this->unavailable);
    }

    public function testALibraryOfDiscBackupsFailsWhileItsFolderIsEmpty(): void
    {
        $this->discs = ['Heat.iso' => true];

        $this->expectRootFailure(fn (): ScanResult => $this->scan(LibraryType::Movie));
        self::assertSame([], $this->reconciledDiscs);
    }

    public function testDiscBackupsOnADriveBelowTheLibraryKeepTheirObservation(): void
    {
        file_put_contents($this->root . '/Alien.iso', 'image');
        $this->discs = ['Alien.iso' => true, 'Gone.iso' => true, 'Absent.iso' => false, 'drive/Heat.iso' => true, 'mounted/VIDEO_TS' => true];
        mkdir($this->root . '/drive');
        mkdir($this->root . '/mounted/VIDEO_TS', recursive: true);

        $result = $this->scan(LibraryType::Movie);

        self::assertSame([$this->root . '/drive', $this->root . '/mounted/VIDEO_TS'], $result->unjudgedFolders);
        self::assertSame([[
            'candidates' => ['Alien.iso'],
            'probed' => ['Alien.iso'],
            'kept' => ['drive/Heat.iso', 'mounted/VIDEO_TS'],
        ]], $this->reconciledDiscs);
    }

    /** The scan listed the images, and the drive left before their content was inspected. */
    public function testADriveThatLeavesBeforeItsDiscBackupsAreInspectedKeepsTheirObservation(): void
    {
        file_put_contents($this->root . '/Alien.iso', 'image');
        mkdir($this->root . '/drive');
        file_put_contents($this->root . '/drive/Heat.iso', 'image');
        $this->discs = ['Alien.iso' => true, 'drive/Heat.iso' => true];

        $result = $this->scan(LibraryType::Movie, beforeProbes: function (): void {
            $this->filesystem->remove($this->root . '/drive');
            mkdir($this->root . '/drive');
        });

        self::assertSame([$this->root . '/drive'], $result->unjudgedFolders);
        self::assertSame([['candidates' => ['Alien.iso'], 'probed' => ['Alien.iso'], 'kept' => ['drive/Heat.iso']]], $this->reconciledDiscs);
    }

    public function testADiscBackupTheScanRefusesBecomesAbsentAndOneItCannotReadDoesNot(): void
    {
        foreach (['Refused', 'Closed'] as $movie) {
            $this->disc($movie . '/VIDEO_TS');
            $this->discs[$movie . '/VIDEO_TS'] = true;
        }
        file_put_contents($this->base . '/outside.vob', 'outside');
        symlink($this->base . '/outside.vob', $this->root . '/Refused/VIDEO_TS/VTS_01_2.VOB');
        chmod($this->root . '/Closed/VIDEO_TS/VIDEO_TS.IFO', 0000);

        $result = $this->scan(LibraryType::Movie);

        self::assertSame([$this->root . '/Closed/VIDEO_TS'], $result->unjudgedFolders);
        self::assertSame([['candidates' => [], 'probed' => [], 'kept' => ['Closed/VIDEO_TS']]], $this->reconciledDiscs);
    }

    /** @param Closure(): ScanResult $scan */
    private function expectRootFailure(Closure $scan, ?string $message = null): void
    {
        try {
            $scan();
            self::fail('The scan must fail.');
        } catch (LibraryRootUnavailableException $failure) {
            self::assertSame(
                $message ?? 'The folder ' . $this->root . ' is empty or cannot be read. If its drive is not connected, connect it. '
                . 'If you emptied it on purpose, put a file named empty.txt into it and scan again.',
                $failure->getMessage(),
            );
        }
        self::assertSame([], array_diff($this->unavailable, [$this->root . '/Title/one.flac']));
    }

    private function scan(LibraryType $type, bool $rescan = false, ?Closure $afterFirstFolder = null, ?Closure $beforeProbes = null): ScanResult
    {
        $library = Library::create('Media', new LibrarySlug('media'), new LibraryPath($this->root), $type, FilesystemType::Local);
        $index = $this->createStub(LibraryFileIndexRepositoryInterface::class);
        $index->method('findAvailableIndexPathMapByLibrary')->willReturnCallback(fn (): array => $this->available);
        $index->method('findAvailableSizesByLibrary')->willReturnCallback(fn (): array => array_map(
            filesize(...),
            array_filter(glob($this->root . '/{,*/}*', GLOB_BRACE) ?: [], is_file(...)),
        ));
        $index->method('findIndexedPathsByLibrary')->willReturnCallback(fn (): array => [...array_keys($this->available), ...$this->unavailable]);
        $index->method('upsert')->willReturnCallback(function (Uuid $libraryId, string $path, string $hash): void {
            $this->available[$path] = $hash;
        });
        $index->method('markUnavailableByPaths')->willReturnCallback(function (Uuid $libraryId, array $paths): void {
            $this->available = array_diff_key($this->available, array_fill_keys($paths, true));
            array_push($this->unavailable, ...$paths);
        });
        $checks = 0;
        $checkpoint = $this->createStub(JobCancellationCheckpointInterface::class);
        // The scan asks before it reads a folder.
        $checkpoint->method('check')->willReturnCallback(static function () use ($afterFirstFolder, &$checks): void {
            if (++$checks === 2) {
                $afterFirstFolder?->__invoke();
            }
        });
        $arguments = [new DirectoryScanner(new NullLogger()), $index, new NullLogger(), $checkpoint, new PassThroughTransaction()];
        if ($type === LibraryType::Music) {
            return new MusicScanner(...$arguments)->scan($library, $rescan);
        }
        if ($type === LibraryType::Publication) {
            return new PublicationScanner(...$arguments)->scan($library, $rescan);
        }
        $movies = new MovieScanner(...[...$arguments, $this->discBackups(), $this->discProbe($beforeProbes)]);

        return $type === LibraryType::Movie
            ? $movies->scan($library, $rescan)
            : new TvScanner($movies)->scan($library, $rescan);
    }

    private function discBackups(): DiscBackupObservationPortInterface
    {
        $backups = $this->createStub(DiscBackupObservationPortInterface::class);
        $backups->method('findKnownPaths')->willReturnCallback(fn (): array => $this->discs);
        $backups->method('reconcile')->willReturnCallback(
            /**
             * @param list<DiscCandidate>  $candidates
             * @param array<string, mixed> $metadata
             * @param list<string>         $kept
             * @return list<DiscBackupObserved>
             */
            function (Uuid $libraryId, array $candidates, array $metadata, array $kept): array {
                $this->reconciledDiscs[] = [
                    'candidates' => array_map(static fn (DiscCandidate $candidate): string => $candidate->relativePath, $candidates),
                    'probed' => array_keys($metadata),
                    'kept' => $kept,
                ];

                return [];
            },
        );

        return $backups;
    }

    /** Inspects a disc backup as long as it is there. */
    private function discProbe(?Closure $beforeProbes): DiscProbePortInterface
    {
        $probe = $this->createStub(DiscProbePortInterface::class);
        $probe->method('probe')->willReturnCallback(function (string $root, string $relativePath) use (&$beforeProbes): ?array {
            $change = $beforeProbes;
            $beforeProbes = null;
            $change?->__invoke();
            clearstatcache();

            return file_exists($root . '/' . $relativePath) ? ['format' => DiscCandidateKind::DvdFolder->value, 'titles' => []] : null;
        });

        return $probe;
    }

    private function known(LibraryType $type, string $title): string
    {
        $path = $this->root . '/' . $title . '.' . self::EXTENSIONS[$type->value];
        $this->available[$path] = 'known';

        return $path;
    }

    private function file(LibraryType $type, string $title): string
    {
        $path = $this->root . '/' . $title . '.' . self::EXTENSIONS[$type->value];
        $this->filesystem->dumpFile($path, ($type === LibraryType::Publication ? "%PDF-1.7\n" : '') . 'content of ' . $title);

        return $path;
    }

    private function disc(string $folder): void
    {
        foreach (['VIDEO_TS.IFO' => 'DVDVIDEO-VMG', 'VTS_01_0.IFO' => 'DVDVIDEO-VTS', 'VTS_01_1.VOB' => 'content'] as $member => $content) {
            $this->filesystem->dumpFile($this->root . '/' . $folder . '/' . $member, $content);
        }
    }
}
