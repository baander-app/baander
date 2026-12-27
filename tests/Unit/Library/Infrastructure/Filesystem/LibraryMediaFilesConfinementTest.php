<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Infrastructure\Filesystem;

use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Library\Infrastructure\Filesystem\MediaFileGuard;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\FunctionHook;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** An import reads a sidecar, and counts a file as present, only inside the library root. */
final class LibraryMediaFilesConfinementTest extends TestCase
{
    private const int LIMIT = 1_048_576;

    private string $directory;
    private string $root;
    private Uuid $libraryId;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-media-confinement-' . (random_bytes(6) |> bin2hex(...));
        $this->root = $this->directory . '/library';
        mkdir($this->root . '/album', 0700, true);
        mkdir($this->directory . '/elsewhere', 0700, true);
        file_put_contents($this->root . '/album/01 Track.flac', 'audio');
        file_put_contents($this->directory . '/elsewhere/secret.txt', "[00:01.00]Not lyrics\n");
        $this->libraryId = new Uuid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testASidecarInsideTheLibraryIsRead(): void
    {
        file_put_contents($this->root . '/album/01 Track.lrc', "[00:01.00]Sidecar line\n");

        self::assertSame("[00:01.00]Sidecar line\n", $this->files()->readSidecar($this->libraryId, $this->root . '/album/01 Track.lrc', self::LIMIT));
    }

    public function testASidecarLinkThatLeavesTheLibraryIsNotRead(): void
    {
        self::assertTrue(symlink($this->directory . '/elsewhere/secret.txt', $this->root . '/album/01 Track.lrc'));

        self::assertNull($this->files()->readSidecar($this->libraryId, $this->root . '/album/01 Track.lrc', self::LIMIT));
    }

    /** Somebody replaces the sidecar after its place was looked up and before it is opened. */
    #[TestWith(['../../elsewhere/secret.txt'])]
    #[TestWith([null])]
    #[RunInSeparateProcess]
    public function testASidecarSwappedBeforeItIsOpenedBringsNothingFromOutside(?string $target): void
    {
        $sidecar = $this->root . '/album/01 Track.lrc';
        file_put_contents($sidecar, "[00:01.00]Sidecar line\n");
        $swapped = false;
        FunctionHook::beforeFirstCall(
            ['App\\Library\\Infrastructure\\Filesystem\\is_file', 'App\\Shared\\Application\\Service\\fopen'],
            static function () use ($sidecar, $target, &$swapped): void {
                unlink($sidecar);
                $target === null ? posix_mkfifo($sidecar, 0600) : symlink($target, $sidecar);
                $swapped = true;
            },
        );

        self::assertNull($this->files()->readSidecar($this->libraryId, $sidecar, self::LIMIT));
        self::assertTrue($swapped);
    }

    public function testTheRealPathOfAFileIsOneInsideTheLibrary(): void
    {
        symlink('01 Track.flac', $this->root . '/album/inside.flac');
        symlink('../../elsewhere/secret.txt', $this->root . '/album/outside.flac');
        $realPath = fn (string $name): ?string => $this->files()->realPath($this->libraryId, $this->root . '/album/' . $name);

        self::assertSame(realpath($this->root) . '/album/01 Track.flac', $realPath('inside.flac'));
        self::assertNull($realPath('outside.flac'));
        self::assertNull($realPath('missing.flac'));
    }

    public function testOnlyARenamedFileAnswersToItsOldName(): void
    {
        rename($this->root . '/album', $this->root . '/renamed');
        symlink('renamed', $this->root . '/album');
        link($this->root . '/renamed/01 Track.flac', $this->root . '/renamed/copy.flac');
        symlink('01 Track.flac', $this->root . '/renamed/link.flac');
        $renamed = fn (string $old, string $new): bool => $this->files()->answersToOldName($this->libraryId, $this->root . '/' . $old, $this->root . '/' . $new);

        self::assertTrue($renamed('album/01 Track.flac', 'renamed/01 Track.flac'));
        self::assertFalse($renamed('renamed/copy.flac', 'renamed/01 Track.flac'), 'Both names are listed.');
        self::assertFalse($renamed('renamed/link.flac', 'renamed/01 Track.flac'), 'A link to a file is a file of its own to a scan.');
        self::assertFalse($renamed('album/missing.flac', 'renamed/01 Track.flac'));
    }

    public function testASidecarOverTheLimitIsNotRead(): void
    {
        file_put_contents($this->root . '/album/01 Track.lrc', str_repeat('x', self::LIMIT + 1));

        self::assertNull($this->files()->readSidecar($this->libraryId, $this->root . '/album/01 Track.lrc', self::LIMIT));
        file_put_contents($this->root . '/album/01 Track.lrc', str_repeat('x', self::LIMIT));
        self::assertSame(self::LIMIT, strlen((string) $this->files()->readSidecar($this->libraryId, $this->root . '/album/01 Track.lrc', self::LIMIT)));
    }

    public function testAMissingSidecarOrAnUnknownLibraryReadsNothing(): void
    {
        self::assertNull($this->files()->readSidecar($this->libraryId, $this->root . '/album/01 Track.lrc', self::LIMIT));
        self::assertNull($this->files(known: false)->readSidecar($this->libraryId, $this->root . '/album/01 Track.flac', self::LIMIT));
    }

    public function testAFileRetargetedOutsideTheLibraryCountsAsMissingAndIsMarkedUnavailable(): void
    {
        $link = $this->root . '/album/02 Linked.flac';
        self::assertTrue(symlink($this->directory . '/elsewhere/secret.txt', $link));
        $present = $this->root . '/album/01 Track.flac';
        $index = $this->createMock(LibraryFileIndexRepositoryInterface::class);
        $index->expects($this->once())->method('markUnavailableByPaths')->with($this->libraryId, [$link]);

        self::assertSame([$link => null], $this->files(index: $index)->markMissingUnavailable($this->libraryId, [$present, $link]));
    }

    private function files(bool $known = true, ?LibraryFileIndexRepositoryInterface $index = null): LibraryMediaFiles
    {
        $libraries = $this->createStub(LibraryRepositoryInterface::class);
        $libraries->method('findByUuid')->willReturn($known ? Library::create(
            name: 'Confined library',
            slug: new LibrarySlug('confined-library'),
            path: new LibraryPath($this->root),
            type: LibraryType::Music,
            filesystemType: FilesystemType::Local,
        ) : null);

        return new LibraryMediaFiles(
            $libraries,
            $index ?? $this->createStub(LibraryFileIndexRepositoryInterface::class),
            new MediaFileGuard(),
            $this->createStub(EntityManagerInterface::class),
            new MockClock(),
            new NullLogger(),
        );
    }
}
