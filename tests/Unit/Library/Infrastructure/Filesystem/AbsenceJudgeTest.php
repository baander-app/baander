<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Infrastructure\Filesystem;

use App\Library\Application\DTO\FolderState;
use App\Library\Infrastructure\Filesystem\AbsenceJudge;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** A missing path shows that a file is gone only while its storage can answer. */
final class AbsenceJudgeTest extends TestCase
{
    private string $base;
    private string $root;

    protected function setUp(): void
    {
        if (posix_getuid() === 0) {
            self::markTestSkipped('No folder is closed to root.');
        }
        $this->base = sys_get_temp_dir() . '/baander-absence-' . (random_bytes(6) |> bin2hex(...));
        $this->root = $this->base . '/library';
        $this->file('Artist/Album/01.flac');
    }

    protected function tearDown(): void
    {
        foreach ([$this->root, $this->root . '/closed', $this->root . '/lost+found'] as $folder) {
            if (is_dir($folder)) {
                chmod($folder, 0755);
            }
        }
        new Filesystem()->remove($this->base);
    }

    public function testAFileThatIsThereIsNotMissing(): void
    {
        self::assertSame([], $this->judge('Artist/Album/01.flac'));
    }

    public function testAnAbsentFileIsGoneWhenItsClosestExistingFolderHoldsAnEntry(): void
    {
        self::assertSame(
            [$this->root . '/Gone/Album/01.flac' => null, $this->root . '/Artist/Album/02.flac' => null, $this->root . '/loose.flac' => null],
            $this->judge('Gone/Album/01.flac', 'Artist/Album/01.flac', 'Artist/Album/02.flac', 'loose.flac'),
            'The missing paths keep their order.',
        );
    }

    #[TestWith(['drive'])]
    #[TestWith(['drive/nested'])]
    public function testAFileBelowAnEmptyFolderIsInDoubt(string $mountPoint): void
    {
        mkdir($this->root . '/' . $mountPoint, recursive: true);

        self::assertSame(
            [$this->root . '/' . $mountPoint . '/Artist/01.flac' => $this->root . '/' . $mountPoint],
            $this->judge($mountPoint . '/Artist/01.flac'),
        );
    }

    #[TestWith([''])]
    #[TestWith(['drive/'])]
    public function testAnyFileInAnEmptiedFolderConfirmsThatItsFilesAreGone(string $folder): void
    {
        new Filesystem()->remove($this->root . '/Artist');
        $this->file($folder . 'empty.txt');

        self::assertSame([$this->root . '/' . $folder . 'Artist/01.flac' => null], $this->judge($folder . 'Artist/01.flac'));
    }

    #[TestWith(['missing'])]
    #[TestWith(['empty'])]
    #[TestWith(['cannot be listed', 0000])]
    #[TestWith(['cannot be searched', 0444])]
    #[TestWith(['cannot be read', 0111])]
    public function testEveryFileIsInDoubtWhileTheLibrarysFolderIsNotListed(string $case, ?int $mode = null): void
    {
        if ($mode === null) {
            new Filesystem()->remove($case === 'missing' ? $this->root : $this->root . '/Artist');
        } else {
            chmod($this->root, $mode);
        }

        self::assertSame([$this->root . '/gone.flac' => $this->root], $this->judge('gone.flac'));
    }

    #[TestWith([0000])]
    #[TestWith([0444])]
    #[TestWith([0111])]
    public function testAFileBelowAFolderThatCannotBeReadIsInDoubt(int $mode): void
    {
        $this->file('closed/01.flac');
        chmod($this->root . '/closed', $mode);

        self::assertSame([$this->root . '/closed/02.flac' => $this->root . '/closed'], $this->judge('closed/02.flac'));
    }

    /** A link stands where the album's folder was, so the old path still leads to the song. */
    public function testAFileWhoseFolderBecameALinkIsGone(): void
    {
        rename($this->root . '/Artist', $this->root . '/The Artist');
        symlink('The Artist', $this->root . '/Artist');

        self::assertSame(
            [$this->root . '/Artist/Album/01.flac' => null],
            $this->judge('Artist/Album/01.flac', 'The Artist/Album/01.flac'),
        );
    }

    /** A link to a file of the library is a file of its own to a scan. */
    public function testALinkToAFileOfTheLibraryIsNotMissing(): void
    {
        symlink('Album/01.flac', $this->root . '/Artist/best.flac');

        self::assertSame([], $this->judge('Artist/best.flac'));
    }

    #[TestWith(['Artist/Album/01.FLAC'])]
    #[TestWith(['artist/Album/01.flac'])]
    #[RunInSeparateProcess]
    public function testAFileRenamedInItsLetterCaseOnlyIsGone(string $oldPath): void
    {
        // The drive answers to each spelling of a name, but lists one.
        eval(<<<'PHP'
            namespace App\Library\Infrastructure\Filesystem;

            function realpath(string $path): string|false
            {
                return \realpath(str_ireplace('artist/album/01.flac', 'Artist/Album/01.flac', $path));
            }
            PHP);

        self::assertSame([$this->root . '/' . $oldPath => null], $this->judge($oldPath, 'Artist/Album/01.flac'));
    }

    /** The system file check leaves this folder on a drive, so a drive that holds nothing else is connected. */
    public function testTheSystemsOwnFolderOnADriveCountsAsAnEntry(): void
    {
        new Filesystem()->remove($this->root . '/Artist');
        mkdir($this->root . '/lost+found', 0000);

        self::assertSame([$this->root . '/Artist/01.flac' => null], $this->judge('Artist/01.flac'));
    }

    public function testALinkIsAsAbsentAsTheFileItPointsTo(): void
    {
        mkdir($this->root . '/drive');
        $links = [
            'to-drive.flac' => '../../drive/01.flac',
            'to-album.flac' => $this->root . '/Artist/Album/deleted.flac',
            'outside.flac' => $this->base . '/elsewhere.flac',
            'outside-gone.flac' => $this->base . '/gone.flac',
        ];
        file_put_contents($this->base . '/elsewhere.flac', 'outside');
        foreach ($links as $name => $target) {
            self::assertTrue(symlink($target, $this->root . '/Artist/Album/' . $name));
        }

        $folder = $this->root . '/Artist/Album/';
        $linked = array_map(static fn (string $name): string => 'Artist/Album/' . $name, array_keys($links));
        self::assertSame([
            $folder . 'to-drive.flac' => $this->root . '/drive',
            $folder . 'to-album.flac' => null,
            $folder . 'outside.flac' => null,
            $folder . 'outside-gone.flac' => null,
        ], $this->judge(...$linked));
    }

    /** A disc backup is known by its folder. */
    public function testAKnownFolderIsInDoubtWhileItIsEmpty(): void
    {
        mkdir($this->root . '/Movie/VIDEO_TS', recursive: true);

        self::assertSame(
            [$this->root . '/Movie/VIDEO_TS' => $this->root . '/Movie/VIDEO_TS'],
            $this->judge('Movie/VIDEO_TS', 'Artist/Album'),
        );
    }

    public function testALibraryReachedThroughALinkIsNamedByItsOwnPath(): void
    {
        $library = $this->base . '/alias';
        self::assertTrue(symlink($this->root, $library));
        new Filesystem()->remove($this->root . '/Artist');

        self::assertSame([$this->root . '/01.flac' => $library], AbsenceJudge::judge($library, [$this->root . '/01.flac']));

        new Filesystem()->remove($this->root);
        self::assertSame([$this->root . '/01.flac' => $library], AbsenceJudge::judge($library, [$this->root . '/01.flac']));
    }

    public function testAFolderWithoutAReadableEntryIsNotListed(): void
    {
        self::assertSame(FolderState::Listed, AbsenceJudge::state($this->root));
        self::assertSame(FolderState::Unreadable, AbsenceJudge::state($this->root . '/none'));
        mkdir($this->root . '/closed');
        self::assertSame(FolderState::Empty, AbsenceJudge::state($this->root . '/closed'));
        symlink('nowhere', $this->root . '/closed/link');
        self::assertSame(FolderState::Listed, AbsenceJudge::state($this->root . '/closed'), 'A link is an entry, wherever it leads.');
        chmod($this->root . '/closed', 0444);
        clearstatcache();
        self::assertSame(FolderState::Unreadable, AbsenceJudge::state($this->root . '/closed'));
    }

    /** @return array<string, string|null> */
    private function judge(string ...$relativePaths): array
    {
        $paths = array_map(fn (string $path): string => $this->root . '/' . $path, array_values($relativePaths));

        return AbsenceJudge::judge($this->root, $paths);
    }

    private function file(string $relativePath): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $relativePath, 'content');
    }
}
