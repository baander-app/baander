<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\PublicationScanner;
use App\Library\Application\ScanResult;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Scanner\DirectoryScanner;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Tests\Fixtures\Messaging\CancelAtCheckpoint;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class PublicationScannerTest extends TestCase
{
    private string $root;
    /** @var array<string, string> path => hash of every indexed file */
    private array $indexed = [];
    /** @var list<list<string>> the relative paths of each published message */
    private array $published = [];
    /** @var list<int> */
    private array $indexedWhenPublished = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-publications-' . (random_bytes(6) |> bin2hex(...));
        new Filesystem()->mkdir($this->root);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testOnlyFilesWithAPdfSignatureAreFoundAtAnyDepth(): void
    {
        $this->file('Sample.Weekly.Week.52.2026.pdf', "%PDF-1.7\n");
        $this->file('Archive/2026/Sample.Weekly.Week.51.2026.PDF', "\xEF\xBB\xBF  %PDF-1.4\n");
        $this->file('renamed.pdf', 'plain text');
        $this->file('Sample.Weekly.Week.52.2026.nfo', 'release notes');
        $this->file('cover.jpg', 'picture');
        $this->file('song.mp3', 'sound');

        $result = $this->scan();

        self::assertSame(2, $result->filesDiscovered);
        self::assertEqualsCanonicalizing(
            [['Sample.Weekly.Week.52.2026.pdf'], ['Archive/2026/Sample.Weekly.Week.51.2026.PDF']],
            $this->published,
        );
    }

    public function testAComicIsAnArchiveOfAnyKindBehindAnyOfItsExtensions(): void
    {
        $archives = ['zip' => "PK\x03\x04", 'rar 4' => "Rar!\x1A\x07\x00", 'rar 5' => "Rar!\x1A\x07\x01\x00", '7z' => "7z\xBC\xAF\x27\x1C", 'tar' => str_repeat("\0", 257) . "ustar\0" . '00'];
        $comics = [];
        foreach ($archives as $kind => $head) {
            foreach (['cbz', 'CBR', 'cb7', 'cbt'] as $extension) {
                $comics[] = [$kind . '/Sample Tales ' . count($comics) . '.' . $extension];
                $this->file($comics[array_key_last($comics)][0], $head);
            }
        }
        $this->file('Sample Tales 1.cbz', "%PDF-1.7\n");
        $this->file('Sample Tales 2.cbr', 'plain text');
        $this->file('Sample Tales 3.cbz', '');
        $this->file('Sample Weekly 4.pdf', "PK\x03\x04");
        $this->file('Sample Tales 5.zip', "PK\x03\x04");
        $this->file('Sample Tales 6.rar', "Rar!\x1A\x07\x00");

        $result = $this->scan();

        self::assertSame(20, $result->filesDiscovered);
        self::assertEqualsCanonicalizing(array_merge(...$comics), array_merge(...$this->published));
    }

    public function testASecondScanOfUnchangedFilesPublishesNothing(): void
    {
        $this->file('Sample.Weekly.Week.52.2026.pdf', "%PDF-1.7\n");
        $this->scan();
        $this->published = [];

        $result = $this->scan();

        self::assertSame([1, 0, 1], [$result->filesDiscovered, $result->filesProcessed, $result->filesSkipped]);
        self::assertSame([], $this->published);
    }

    public function testAFolderWithManyFilesIsPublishedInParts(): void
    {
        foreach (range(1, 101) as $number) {
            $this->file("Sample.Comics.Nr.$number.pdf", "%PDF-1.7\n$number");
        }

        $result = $this->scan();

        self::assertSame(101, $result->filesProcessed);
        self::assertSame([50, 50, 1], array_map(count(...), $this->published));
    }

    public function testAllFoldersAreIndexedBeforeTheFirstOneIsPublished(): void
    {
        $this->file('A/Sample.Weekly.Week.52.2026.pdf', "%PDF-1.7\na");
        $this->file('B/Sample.Weekly.Week.51.2026.pdf', "%PDF-1.7\nb");

        $this->scan();

        self::assertSame([2, 2], $this->indexedWhenPublished);
    }

    private function file(string $name, string $content): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $name, $content);
    }

    private function scan(): ScanResult
    {
        $index = $this->createStub(LibraryFileIndexRepositoryInterface::class);
        $index->method('findAvailableIndexPathMapByLibrary')->willReturnCallback(fn (): array => $this->indexed);
        $index->method('upsert')->willReturnCallback(function (Uuid $libraryId, string $path, string $hash): void {
            $this->indexed[$path] = $hash;
        });
        $scanner = new PublicationScanner(
            new DirectoryScanner(new NullLogger()),
            $index,
            new NullLogger(),
            new CancelAtCheckpoint(),
            new PassThroughTransaction(),
        );

        return $scanner->scan(
            Library::create('Magazines', new LibrarySlug('magazines'), new LibraryPath($this->root), LibraryType::Publication, FilesystemType::Local),
            publishDirectory: function (string $directory, array $files): void {
                $this->indexedWhenPublished[] = count($this->indexed);
                $this->published[] = array_map(static fn (DiscoveredFile $file): string => $file->relativePath, $files);
            },
        );
    }
}
