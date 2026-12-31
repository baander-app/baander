<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application;

use App\Library\Application\BookScanner;
use App\Library\Application\DTO\DirectoryScan;
use App\Library\Application\DTO\FolderState;
use App\Library\Application\DTO\MediaFile;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Port\OutdatedBookFilesInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Tests\Fixtures\Messaging\CancelAtCheckpoint;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class BookScannerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-books-' . (random_bytes(6) |> bin2hex(...));
        new Filesystem()->mkdir($this->root);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    /** A file system lists the entries of a folder in an order of its own. */
    public function testFilesAreImportedInTheOrderOfTheirNames(): void
    {
        $names = ['Ove Sprogøe - Fyret.epub', 'Fyrmesteren 2.epub', 'Fyrmesteren 1.epub'];
        $published = [];

        $this->scanner($names)->scan(
            Library::create('Books', new LibrarySlug('books'), new LibraryPath($this->root), LibraryType::Book, FilesystemType::Local),
            publishDirectory: static function (string $directory, array $files) use (&$published): void {
                $published[] = array_map(static fn (DiscoveredFile $file): string => $file->relativePath, $files);
            },
        );

        self::assertSame([['Fyrmesteren 1.epub', 'Fyrmesteren 2.epub', 'Ove Sprogøe - Fyret.epub']], $published);
    }

    /** @param list<string> $names in the order in which the file system lists them */
    private function scanner(array $names): BookScanner
    {
        $files = array_map(function (string $name): MediaFile {
            file_put_contents($this->root . '/' . $name, "PK\x03\x04" . $name);

            return new MediaFile($this->root . '/' . $name, $name, 'epub', strlen($name) + 4, 1);
        }, $names);
        $directory = $this->createStub(DirectoryScannerPortInterface::class);
        $directory->method('scan')->willReturn(new DirectoryScan($this->root, FolderState::Listed, $files));

        return new BookScanner(
            $directory,
            $this->createStub(LibraryFileIndexRepositoryInterface::class),
            $this->createStub(OutdatedBookFilesInterface::class),
            new NullLogger(),
            new CancelAtCheckpoint(),
            new PassThroughTransaction(),
        );
    }
}
