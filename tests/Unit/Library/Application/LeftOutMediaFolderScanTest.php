<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application;

use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\MusicScanner;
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

/**
 * A deployment starts without a media folder whose drive is missing. Its containers then have the
 * directories that the fixture lists and that the deployment package's tests take from the
 * rendered mounts, so the library's folder is not there at all.
 */
final class LeftOutMediaFolderScanTest extends TestCase
{
    private string $container;

    protected function setUp(): void
    {
        $this->container = sys_get_temp_dir() . '/baander-left-out-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->container);
    }

    public function testALibraryWhoseFolderIsLeftOutKeepsEveryTitleAndTheOthersAreScanned(): void
    {
        $json = (string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/Library/left-out-media-folder.json');
        $deployment = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        foreach ($deployment['mounted'] as $directory) {
            new Filesystem()->dumpFile($this->container . $directory . '/Artist/here.flac', 'song');
        }

        foreach (array_keys($deployment['mediaFolders']) as $name) {
            $root = $this->container . '/media/' . $name;
            $gone = [];
            if (!isset($deployment['leftOut'][$name])) {
                $this->scan($root, $gone);
                self::assertSame([$root . '/Artist/deleted.flac'], $gone);
                continue;
            }
            try {
                $this->scan($root, $gone);
                self::fail('A library without its folder was scanned.');
            } catch (LibraryRootUnavailableException) {
                self::assertSame([], $gone);
            }
        }
    }

    /** @param list<string> $gone the paths that lost their file */
    private function scan(string $root, array &$gone): void
    {
        $index = $this->createStub(LibraryFileIndexRepositoryInterface::class);
        $known = [$root . '/Artist/here.flac' => 'known', $root . '/Artist/deleted.flac' => 'known'];
        $index->method('findAvailableIndexPathMapByLibrary')->willReturn($known);
        $index->method('findIndexedPathsByLibrary')->willReturn(array_keys($known));
        $index->method('markUnavailableByPaths')->willReturnCallback(static function (Uuid $libraryId, array $paths) use (&$gone): void {
            array_push($gone, ...$paths);
        });
        $library = Library::create('Media', new LibrarySlug('media'), new LibraryPath($root), LibraryType::Music, FilesystemType::Local);
        new MusicScanner(new DirectoryScanner(new NullLogger()), $index, new NullLogger(), new CancelAtCheckpoint(), new PassThroughTransaction())
            ->scan($library, false, static function (): void {
            });
    }
}
