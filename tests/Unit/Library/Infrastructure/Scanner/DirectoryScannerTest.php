<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Infrastructure\Scanner;

use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Infrastructure\Scanner\DirectoryScanner;
use App\Library\Infrastructure\Scanner\DiscFolderMembers;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\DTO\FolderState;
use App\Library\Application\DTO\MediaFile;
use App\Tests\Fixtures\FunctionHook;
use Closure;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;

/** Discovery follows a file link only while its target stays inside the library. */
final class DirectoryScannerTest extends TestCase
{
    private string $directory;
    private string $root;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-directory-scanner-' . (random_bytes(6) |> bin2hex(...));
        $this->root = $this->directory . '/library';
        mkdir($this->root . '/album', 0700, true);
        mkdir($this->directory . '/elsewhere', 0700, true);
        file_put_contents($this->root . '/album/track.flac', 'inside');
        file_put_contents($this->directory . '/elsewhere/private.mkv', 'outside');
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        foreach (is_dir($this->root) ? new FilesystemIterator($this->root) : [] as $folder) {
            if ($folder->isDir() && !$folder->isLink()) {
                chmod($folder->getPathname(), 0700);
            }
        }
        new Filesystem()->remove($this->directory);
    }

    /** The header is checked by its name before it is read; a FIFO in its place would hold the scan. */
    #[RunInSeparateProcess]
    public function testADiscHeaderSwappedForAFifoDoesNotHoldTheScan(): void
    {
        $header = $this->root . '/Heat/VIDEO_TS/VIDEO_TS.IFO';
        new Filesystem()->dumpFile($header, 'DVDVIDEO-VMG');
        $release = null;
        FunctionHook::beforeFirstCall(
            ['App\\Library\\Infrastructure\\Scanner\\is_readable', 'App\\Shared\\Application\\Service\\fopen'],
            static function () use ($header, &$release): void {
                unlink($header);
                posix_mkfifo($header, 0600);
                // Ends an open that waits, so that the scan fails this test instead of holding it.
                $release = proc_open(['sh', '-c', 'sleep 4; : > "$1"', 'sh', $header], [], $pipes);
            },
        );
        $startedAt = hrtime(true);

        self::assertSame([], new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root . '/Heat'))->sources);
        self::assertIsResource($release);
        self::assertLessThan(2_000_000_000, hrtime(true) - $startedAt);
        proc_terminate($release, SIGKILL);
    }

    /** @return iterable<string, array{Closure(string): mixed, FolderState}> */
    public static function rootFolders(): iterable
    {
        $filesystem = new Filesystem();
        yield 'missing' => [$filesystem->remove(...), FolderState::Unreadable];
        yield 'not a folder' => [static function (string $root) use ($filesystem): void {
            $filesystem->remove($root);
            $filesystem->dumpFile($root, 'a file');
        }, FolderState::Unreadable];
        yield 'closed' => [static fn (string $root): bool => chmod($root, 0000), FolderState::Unreadable];
        yield 'entries without a readable status' => [static fn (string $root): bool => chmod($root, 0444), FolderState::Unreadable];
        yield 'empty' => [static function (string $root) use ($filesystem): void {
            $filesystem->remove($root . '/album');
        }, FolderState::Empty];
    }

    /** @param Closure(string): mixed $change */
    #[DataProvider('rootFolders')]
    public function testTheStateOfTheLibrarysFolderIsReportedInsteadOfThrown(Closure $change, FolderState $state): void
    {
        $this->skipAsRoot();
        $change($this->root);

        foreach (['scan', 'scanSources'] as $walk) {
            $scan = new DirectoryScanner($this->logger)->$walk(new LibraryPath($this->root));

            self::assertSame($state, $scan->rootState, $walk);
            self::assertSame([], $scan->sources, $walk);
        }
        if (is_dir($this->root)) {
            chmod($this->root, 0700);
        }
    }

    public function testAFolderThatCannotBeReadIsSkippedAndReportedWhileTheOthersAreScanned(): void
    {
        $this->skipAsRoot();
        foreach (['closed' => 0000, 'hidden' => 0444, 'lost+found' => 0000] as $folder => $mode) {
            mkdir($this->root . '/' . $folder);
            file_put_contents($this->root . '/' . $folder . '/track.flac', 'unreachable');
            chmod($this->root . '/' . $folder, $mode);
        }

        foreach (['scan', 'scanSources'] as $walk) {
            $scan = new DirectoryScanner($this->logger)->$walk(new LibraryPath($this->root));

            self::assertSame(FolderState::Listed, $scan->rootState);
            self::assertSame([$this->root . '/album/track.flac'], array_map(static fn (MediaFile $file): string => $file->getAbsolutePath(), $scan->sources));
            self::assertEqualsCanonicalizing([$this->root . '/closed', $this->root . '/hidden'], $scan->unreadableFolders);
        }
    }

    public function testDiscFoldersTheScanJudgedAreReportedWithWhatTheyHold(): void
    {
        $accepted = $this->root . '/accepted/VIDEO_TS';
        $refused = $this->root . '/refused/VIDEO_TS';
        $this->completeDisc($accepted);
        $this->completeDisc($refused);
        self::assertTrue(symlink($this->directory . '/elsewhere/private.mkv', $refused . '/VTS_01_2.VOB'));

        $scan = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root));

        self::assertEqualsCanonicalizing([$accepted, $refused], $scan->discFolders);
        self::assertTrue($scan->belongsToDisc($refused));
        self::assertTrue($scan->belongsToDisc($accepted . '/VTS_01_1.VOB'));
        self::assertFalse($scan->belongsToDisc($this->root . '/accepted'));
        self::assertSame([], $scan->unreadableFolders);
    }

    /** @return iterable<string, array{string, string, int}> the disc folder, the entry in it and its new mode */
    public static function unreadableDiscMembers(): iterable
    {
        yield 'DVD manager' => ['VIDEO_TS', 'VIDEO_TS.IFO', 0000];
        yield 'DVD title' => ['VIDEO_TS', 'VTS_01_0.IFO', 0000];
        yield 'Blu-ray index' => ['BDMV', 'index.bdmv', 0000];
        yield 'Blu-ray folder' => ['BDMV', 'BACKUP', 0000];
    }

    /** A drive that fails must not read as a backup that is no longer one. */
    #[DataProvider('unreadableDiscMembers')]
    public function testADiscFolderWhoseContentCannotBeReadIsReportedUnreadableAndNotJudged(string $directory, string $member, int $mode): void
    {
        $this->skipAsRoot();
        $disc = $this->root . '/movie/' . $directory;
        $this->completeDisc($disc);
        mkdir($disc . '/BACKUP');
        chmod($disc . '/' . $member, $mode);

        $scan = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root));

        self::assertContains($disc, $scan->unreadableFolders);
        self::assertSame([], $scan->discFolders);
        self::assertContainsOnlyInstancesOf(MediaFile::class, $scan->sources);
        self::assertSame(FolderState::Unreadable, new DirectoryScanner($this->logger)->scanSources(new LibraryPath($disc))->rootState);
        chmod($disc . '/' . $member, 0700);
    }

    private function skipAsRoot(): void
    {
        if (posix_getuid() === 0) {
            self::markTestSkipped('No folder is closed to root.');
        }
    }

    public function testALinkWhoseTargetLeavesTheLibraryIsSkippedAndReported(): void
    {
        $link = $this->root . '/album/Holiday Clip (2021).mkv';
        self::assertTrue(symlink($this->directory . '/elsewhere/private.mkv', $link));

        self::assertSame([$this->root . '/album/track.flac'], $this->scan($this->root));
        self::assertSame([['warning', $link]], $this->logger->records);
    }

    public function testALinkWhoseTargetStaysInsideTheLibraryIsDiscoveredUnderItsOwnName(): void
    {
        self::assertTrue(symlink('track.flac', $this->root . '/album/alias.flac'));

        self::assertSame([$this->root . '/album/alias.flac', $this->root . '/album/track.flac'], $this->scan($this->root));
        self::assertSame([], $this->logger->records);
    }

    public function testALinkRetargetedOutsideIsSkippedByTheNextScan(): void
    {
        $link = $this->root . '/album/alias.flac';
        self::assertTrue(symlink($this->root . '/album/track.flac', $link));
        self::assertContains($link, $this->scan($this->root));
        self::assertTrue(unlink($link));
        self::assertTrue(symlink($this->directory . '/elsewhere/private.mkv', $link));

        self::assertNotContains($link, $this->scan($this->root));
    }

    public function testALibraryWhoseRootIsALinkStillDiscoversItsFiles(): void
    {
        $alias = $this->directory . '/library-alias';
        self::assertTrue(symlink($this->root, $alias));

        self::assertSame([realpath($this->root) . '/album/track.flac'], $this->scan($alias));
    }

    public function testASiblingDirectorySharingTheRootsPrefixIsOutside(): void
    {
        mkdir($this->directory . '/library-other', 0700);
        file_put_contents($this->directory . '/library-other/track.flac', 'sibling');
        self::assertTrue(symlink($this->directory . '/library-other/track.flac', $this->root . '/album/sibling.flac'));

        self::assertSame([$this->root . '/album/track.flac'], $this->scan($this->root));
    }

    public function testDiscFoldersAreSingleTypedCandidatesOnlyWhenOptedIn(): void
    {
        $dvd = $this->root . '/movie/VIDEO_TS';
        mkdir($dvd, 0700, true);
        file_put_contents($dvd . '/VIDEO_TS.IFO', 'DVDVIDEO-VMG');
        file_put_contents($dvd . '/VTS_01_0.IFO', 'DVDVIDEO-VTS');
        file_put_contents($dvd . '/VTS_01_1.VOB', 'content');
        file_put_contents($dvd . '/poster.jpg', 'sidecar');
        $scanner = new DirectoryScanner($this->logger);

        $sources = $scanner->scanSources(new LibraryPath($this->root))->sources;
        $discs = array_values(array_filter($sources, static fn($source): bool => $source instanceof DiscCandidate));

        self::assertCount(2, $sources);
        self::assertCount(1, $discs);
        self::assertSame($dvd, $discs[0]->absolutePath);
        self::assertSame('movie/VIDEO_TS', $discs[0]->relativePath);
        self::assertSame(DiscCandidateKind::DvdFolder, $discs[0]->kind);
        self::assertContains($dvd . '/poster.jpg', $this->scan($this->root));
    }

    public function testBlurayStructureAndIsoRequireFurtherContentProbing(): void
    {
        $disc = $this->root . '/movie/BDMV';
        foreach (['PLAYLIST', 'CLIPINF', 'STREAM'] as $directory) {
            mkdir($disc . '/' . $directory, 0700, true);
        }
        file_put_contents($disc . '/index.bdmv', 'INDX0200');
        file_put_contents($disc . '/MovieObject.bdmv', 'MOBJ0200');
        file_put_contents($disc . '/PLAYLIST/00001.mpls', 'MPLS0200');
        file_put_contents($disc . '/CLIPINF/00001.clpi', 'HDMV0200');
        file_put_contents($disc . '/STREAM/00001.m2ts', 'content');
        file_put_contents($this->root . '/unknown.ISO', 'not an ISO filesystem');
        $sources = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root))->sources;
        $kinds = array_filter($sources, static fn($source): bool => $source instanceof DiscCandidate)
            |> array_values(...)
            |> (static fn(array $discs): array => array_map(static fn(DiscCandidate $disc): DiscCandidateKind => $disc->kind, $discs));

        self::assertEqualsCanonicalizing([DiscCandidateKind::BlurayFolder, DiscCandidateKind::IsoImage], $kinds);
        self::assertCount(3, $sources);
        self::assertNotContains($this->root . '/unknown.ISO', $this->scan($this->root));
    }

    public function testIncompleteAndEscapingDiscStructuresAreNotRecognized(): void
    {
        $disc = $this->root . '/VIDEO_TS';
        mkdir($disc);
        file_put_contents($disc . '/VIDEO_TS.IFO', 'DVDVIDEO-VMG');
        file_put_contents($disc . '/VTS_01_0.IFO', 'DVDVIDEO-VTS');
        symlink($this->directory . '/elsewhere/private.mkv', $disc . '/VTS_01_1.VOB');
        file_put_contents($disc . '/poster.jpg', 'ordinary sidecar');
        symlink($this->directory . '/elsewhere/private.mkv', $this->root . '/escape.iso');
        symlink($this->directory . '/missing.iso', $this->root . '/dangling.iso');

        $sources = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root))->sources;

        self::assertCount(2, $sources);
        self::assertContainsOnlyInstancesOf(MediaFile::class, $sources);
        self::assertContains(['warning', $disc], $this->logger->records);
        self::assertContains(['warning', $this->root . '/escape.iso'], $this->logger->records);
    }

    public function testACompleteDiscCanBeTheLibraryRootIncludingARootSymlink(): void
    {
        $disc = $this->root . '/VIDEO_TS';
        mkdir($disc);
        file_put_contents($disc . '/VIDEO_TS.IFO', 'DVDVIDEO-VMG');
        file_put_contents($disc . '/VTS_01_0.IFO', 'DVDVIDEO-VTS');
        file_put_contents($disc . '/VTS_01_1.VOB', 'content');
        symlink($disc, $this->directory . '/disc-alias');

        $sources = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->directory . '/disc-alias'))->sources;

        self::assertCount(1, $sources);
        self::assertInstanceOf(DiscCandidate::class, $sources[0]);
        self::assertSame($disc, $sources[0]->absolutePath);
        self::assertSame('.', $sources[0]->relativePath);
    }

    public function testDiscFolderNamesMayContainGlobMetacharacters(): void
    {
        $disc = $this->root . '/Movie [2026]/VIDEO_TS';
        mkdir($disc, 0700, true);
        file_put_contents($disc . '/VIDEO_TS.IFO', 'DVDVIDEO-VMG');
        file_put_contents($disc . '/VTS_01_0.IFO', 'DVDVIDEO-VTS');
        file_put_contents($disc . '/VTS_01_1.VOB', 'content');

        $sources = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root))->sources;
        $discs = array_values(array_filter($sources, static fn($source): bool => $source instanceof DiscCandidate));

        self::assertCount(1, $discs);
        self::assertSame($disc, $discs[0]->absolutePath);
    }

    public function testDiscMembersCannotBeBorrowedFromAnotherDiscInTheLibrary(): void
    {
        $disc = $this->root . '/VIDEO_TS';
        mkdir($disc);
        file_put_contents($disc . '/VIDEO_TS.IFO', 'DVDVIDEO-VMG');
        file_put_contents($disc . '/VTS_01_0.IFO', 'DVDVIDEO-VTS');
        symlink($this->root . '/album/track.flac', $disc . '/VTS_01_1.VOB');

        $sources = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root))->sources;

        self::assertContainsOnlyInstancesOf(MediaFile::class, $sources);
        self::assertSame([['warning', $disc]], $this->logger->records);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function malformedDiscMembers(): iterable
    {
        yield 'DVD manager' => ['VIDEO_TS', 'VIDEO_TS.IFO', 'not a DVD'];
        yield 'DVD title' => ['VIDEO_TS', 'VTS_01_0.IFO', 'DVDVIDEO'];
        yield 'DVD missing stream' => ['VIDEO_TS', 'VTS_01_1.VOB', ''];
        yield 'Blu-ray index' => ['BDMV', 'index.bdmv', 'not a Blu-ray'];
        yield 'Blu-ray objects' => ['BDMV', 'MovieObject.bdmv', 'MOB'];
        yield 'Blu-ray playlist' => ['BDMV', 'PLAYLIST/00001.mpls', ''];
        yield 'Blu-ray clip' => ['BDMV', 'CLIPINF/00001.clpi', ''];
        yield 'Blu-ray missing stream' => ['BDMV', 'STREAM/00001.m2ts', ''];
    }

    #[DataProvider('malformedDiscMembers')]
    public function testFolderNamesDoNotSubstituteForConfinedDiscStructure(string $directory, string $member, string $contents): void
    {
        $disc = $this->root . '/' . $directory;
        $this->completeDisc($disc);
        if ($contents === '') {
            unlink($disc . '/' . $member);
        } else {
            file_put_contents($disc . '/' . $member, $contents);
        }

        $sources = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root))->sources;

        self::assertContainsOnlyInstancesOf(MediaFile::class, $sources);
        self::assertSame([['warning', $disc]], $this->logger->records);
    }

    /**
     * @return iterable<string, array{string, string, string}> the disc folder, a member relative to it and the
     *     member's link target outside the library
     */
    public static function escapingDiscMembers(): iterable
    {
        yield 'second DVD title stream' => ['VIDEO_TS', 'VTS_01_2.VOB', 'elsewhere/private.mkv'];
        yield 'second Blu-ray clip' => ['BDMV', 'STREAM/00002.m2ts', 'elsewhere/private.mkv'];
        yield 'Blu-ray Java directory' => ['BDMV', 'JAR', 'elsewhere'];
        yield 'Blu-ray certificate beside BDMV' => ['BDMV', '../CERTIFICATE/id.bdmv', 'elsewhere/private.mkv'];
        yield 'dangling Blu-ray clip' => ['BDMV', 'STREAM/00003.m2ts', 'elsewhere/missing.m2ts'];
    }

    #[DataProvider('escapingDiscMembers')]
    public function testAMemberLeavingTheBackupRefusesTheWholeFolder(string $directory, string $member, string $target): void
    {
        $disc = $this->root . '/movie/' . $directory;
        $this->completeDisc($disc);
        $link = $disc . '/' . $member;
        if (!is_dir(dirname($link))) {
            mkdir(dirname($link), 0700, true);
        }
        self::assertTrue(symlink($this->directory . '/' . $target, $link));

        $sources = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root))->sources;

        self::assertContainsOnlyInstancesOf(MediaFile::class, $sources);
        self::assertSame([['warning', $disc]], $this->logger->records);
    }

    public function testADiscFolderPastTheEntryLimitIsSkippedWithAWarning(): void
    {
        $atTheLimit = $this->root . '/dvd/VIDEO_TS';
        $pastTheLimit = $this->root . '/bluray/BDMV';
        // Three entries for the DVD; eight for the Blu-ray, its directories counted.
        $this->completeDisc($atTheLimit);
        $this->completeDisc($pastTheLimit);

        $sources = new DirectoryScanner($this->logger, discEntryLimit: 3)->scanSources(new LibraryPath($this->root))->sources;
        $discs = array_filter($sources, static fn($source): bool => $source instanceof DiscCandidate)
            |> array_values(...)
            |> (static fn(array $discs): array => array_map(static fn(DiscCandidate $disc): string => $disc->absolutePath, $discs));

        self::assertSame([$atTheLimit], $discs);
        self::assertSame([['warning', $pastTheLimit]], $this->logger->records);
    }

    /**
     * @return iterable<string, array{string, int, string|null}> the disc folder, the scanner's entry limit and a
     *     member linked outside the library
     */
    public static function refusedBackups(): iterable
    {
        yield 'Blu-ray folder past the entry limit' => ['bluray/BDMV', 3, null];
        yield 'DVD folder with an escaping member' => ['dvd/VIDEO_TS', DiscFolderMembers::ENTRY_LIMIT, 'VTS_01_2.VOB'];
    }

    #[DataProvider('refusedBackups')]
    public function testTheScanDoesNotDescendIntoARefusedBackup(string $folder, int $entryLimit, ?string $escapingMember): void
    {
        $disc = $this->root . '/' . $folder;
        $this->completeDisc($disc);
        file_put_contents($disc . '/padding.mkv', 'inside the backup');
        if ($escapingMember !== null) {
            self::assertTrue(symlink($this->directory . '/elsewhere/private.mkv', $disc . '/' . $escapingMember));
        }

        $sources = new DirectoryScanner($this->logger, discEntryLimit: $entryLimit)->scanSources(new LibraryPath($this->root))->sources;

        self::assertSame(
            [$this->root . '/album/track.flac'],
            array_map(static fn(MediaFile|DiscCandidate $source): string => $source instanceof MediaFile ? $source->getAbsolutePath() : $source->absolutePath, $sources),
        );
        self::assertSame([['warning', $disc]], $this->logger->records);
    }

    public function testARefusedBackupAtTheLibraryRootYieldsNothing(): void
    {
        $disc = $this->root . '/VIDEO_TS';
        $this->completeDisc($disc);
        file_put_contents($disc . '/padding.mkv', 'inside the backup');

        $sources = new DirectoryScanner($this->logger, discEntryLimit: 2)->scanSources(new LibraryPath($disc))->sources;

        self::assertSame([], $sources);
        self::assertSame([['warning', $disc]], $this->logger->records);
    }

    public function testLinksThatStayInsideTheBackupKeepTheFolder(): void
    {
        $dvd = $this->root . '/dvd/VIDEO_TS';
        $bluray = $this->root . '/bluray/BDMV';
        $this->completeDisc($dvd);
        $this->completeDisc($bluray);
        mkdir($this->root . '/bluray/CERTIFICATE');
        self::assertTrue(symlink('VTS_01_1.VOB', $dvd . '/VTS_01_2.VOB'));
        self::assertTrue(symlink('00001.m2ts', $bluray . '/STREAM/00002.m2ts'));
        self::assertTrue(symlink('.', $bluray . '/BACKUP'));
        self::assertTrue(symlink('../BDMV/index.bdmv', $this->root . '/bluray/CERTIFICATE/id.bdmv'));

        $sources = new DirectoryScanner($this->logger)->scanSources(new LibraryPath($this->root))->sources;
        $kinds = array_filter($sources, static fn($source): bool => $source instanceof DiscCandidate)
            |> array_values(...)
            |> (static fn(array $discs): array => array_map(static fn(DiscCandidate $disc): DiscCandidateKind => $disc->kind, $discs));

        self::assertEqualsCanonicalizing([DiscCandidateKind::DvdFolder, DiscCandidateKind::BlurayFolder], $kinds);
        self::assertSame([], $this->logger->records);
    }

    /** Writes the smallest member set the scanner recognizes for a VIDEO_TS or BDMV folder. */
    private function completeDisc(string $disc): void
    {
        $members = basename($disc) === 'VIDEO_TS'
            ? [
                'VIDEO_TS.IFO' => 'DVDVIDEO-VMG',
                'VTS_01_0.IFO' => 'DVDVIDEO-VTS',
                'VTS_01_1.VOB' => 'content',
            ]
            : [
                'index.bdmv' => 'INDX0200',
                'MovieObject.bdmv' => 'MOBJ0200',
                'PLAYLIST/00001.mpls' => 'MPLS0200',
                'CLIPINF/00001.clpi' => 'HDMV0200',
                'STREAM/00001.m2ts' => 'content',
            ];
        foreach ($members as $name => $value) {
            if (!is_dir(dirname($disc . '/' . $name))) {
                mkdir(dirname($disc . '/' . $name), 0700, true);
            }
            file_put_contents($disc . '/' . $name, $value);
        }
    }

    /** @return list<string> the absolute paths discovered, sorted */
    private function scan(string $root): array
    {
        $paths = array_map(
            static fn(MediaFile $file): string => $file->getAbsolutePath(),
            new DirectoryScanner($this->logger)->scan(new LibraryPath($root))->sources,
        );
        sort($paths);

        return $paths;
    }
}

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string}> the level and path of each record */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) ($context['path'] ?? '')];
    }
}
