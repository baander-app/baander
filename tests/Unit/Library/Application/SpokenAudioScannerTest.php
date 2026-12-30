<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application;

use App\Library\Application\SpokenAudioScanner;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Scanner\DirectoryScanner;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\SpokenAudio\Application\Service\SpokenAudioFolders;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Tests\Fixtures\Messaging\CancelAtCheckpoint;
use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class SpokenAudioScannerTest extends TestCase
{
    private string $root;
    /** @var array<string, string> path => hash of every indexed file */
    private array $indexed = [];
    /** @var array<string, list<string>> the relative paths of each published message, by its folder below the library's */
    private array $published = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-audiobooks-' . (random_bytes(6) |> bin2hex(...));
        new Filesystem()->mkdir($this->root);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testTheDiscsOfABookAreOneMessageAndEachBookFolderIsItsOwn(): void
    {
        foreach (
            [
                'Loose.m4b', 'Nora Ellis/Salt Road/CD1/01.mp3', 'Nora Ellis/Salt Road/CD2/01.mp3', 'Nora Ellis/Salt Road/cover.jpg',
                'Nora Ellis/Tides/1/01.mp3', 'Nora Ellis/Tides/2/Part 1/01.mp3', 'Nora Ellis/Winter Letters/01.mp3',
            ] as $file
        ) {
            $this->file($file);
        }

        $this->scan();

        self::assertEquals(
            [
                '' => ['Loose.m4b'],
                '/Nora Ellis/Salt Road' => ['Nora Ellis/Salt Road/CD1/01.mp3', 'Nora Ellis/Salt Road/CD2/01.mp3', 'Nora Ellis/Salt Road/cover.jpg'],
                '/Nora Ellis/Tides' => ['Nora Ellis/Tides/1/01.mp3', 'Nora Ellis/Tides/2/Part 1/01.mp3'],
                '/Nora Ellis/Winter Letters' => ['Nora Ellis/Winter Letters/01.mp3'],
            ],
            $this->published,
        );
    }

    public function testOnlyAudioAndTheFilesThatDescribeABookAreFound(): void
    {
        $described = ['Folder.JPG', 'cover.png', 'desc.txt', 'metadata.json', 'metadata.opf', 'part.cue', 'part.mp3', 'reader.txt'];
        foreach ([...$described, 'back.jpg', 'notes.txt', 'package.json', 'book.pdf', 'trailer.mp4', 'info.nfo'] as $file) {
            $this->file('Salt Road/' . $file);
        }

        $this->scan();

        self::assertSame(['/Salt Road' => array_map(static fn (string $file): string => 'Salt Road/' . $file, $described)], $this->published);
    }

    public function testTheSeasonsOfAShowAreOneMessageWithTheFilesThatDescribeItsEpisodes(): void
    {
        $described = ['Harbour/Season 1/01.INFO.json', 'Harbour/Season 1/01.jpg', 'Harbour/Season 1/01.mp3', 'Harbour/folder.jpg', 'Harbour/tvshow.nfo'];
        foreach ([...$described, 'Harbour/metadata.json', 'Harbour/notes.txt', 'Harbour/._folder.jpg', '1984/01.mp3', 'Loose.mp3'] as $file) {
            $this->file($file);
        }

        $this->scan(type: LibraryType::Podcast);

        self::assertEquals(['' => ['Loose.mp3'], '/1984' => ['1984/01.mp3'], '/Harbour' => $described], $this->published);
    }

    /** An import that knows where each file went keeps a moved book apart from the one that took its folder. */
    public function testAllFoldersAreIndexedBeforeTheFirstOneIsPublished(): void
    {
        $this->file('Salt Road/01.mp3');
        $this->file('Winter Letters/01.mp3');
        $indexed = [];

        $this->scan(function () use (&$indexed): void {
            $indexed[] = count($this->indexed);
        });

        self::assertSame([2, 2], $indexed);
    }

    /** macOS writes them beside each file on drives that have no room for its attributes. */
    public function testTheAttributeFilesOfMacosAreNoAudio(): void
    {
        $this->file('Salt Road/01.mp3');
        $this->file('Salt Road/._01.mp3');

        $this->scan();

        self::assertSame(['/Salt Road' => ['Salt Road/01.mp3']], $this->published);
    }

    private function file(string $name): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $name, $name);
    }

    /** @param (Closure(): void)|null $whenPublished */
    private function scan(?Closure $whenPublished = null, LibraryType $type = LibraryType::Audiobook): void
    {
        $index = $this->createStub(LibraryFileIndexRepositoryInterface::class);
        $index->method('findAvailableIndexPathMapByLibrary')->willReturnCallback(fn (): array => $this->indexed);
        $index->method('upsert')->willReturnCallback(function (Uuid $libraryId, string $path, string $hash): void {
            $this->indexed[$path] = $hash;
        });
        new SpokenAudioScanner(
            new DirectoryScanner(new NullLogger()),
            $index,
            new SpokenAudioFolders(),
            new NullLogger(),
            new CancelAtCheckpoint(),
            new PassThroughTransaction(),
        )->scan(
            Library::create('Audiobooks', new LibrarySlug('audiobooks'), new LibraryPath($this->root), $type, FilesystemType::Local),
            publishDirectory: function (string $directory, array $files) use ($whenPublished): void {
                $whenPublished?->__invoke();
                $paths = array_map(static fn (DiscoveredFile $file): string => $file->relativePath, $files);
                sort($paths);
                $this->published[substr($directory, strlen($this->root))] = $paths;
            },
        );
    }
}
