<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Infrastructure\Filesystem;

use App\Library\Application\Exception\KeptLibraryFolderException;
use App\Library\Infrastructure\Filesystem\KeptLibraryFolders;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\PublicId;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class KeptLibraryFoldersTest extends TestCase
{
    private string $base;
    private string $storage;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/baander-kept-folders-' . (random_bytes(6) |> bin2hex(...));
        $this->storage = $this->base . '/storage';
        new Filesystem()->dumpFile($this->base . '/media/Harbour Talk/01.mp3', 'an episode of the household');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->base);
    }

    public function testTheFirstFolderMakesTheStorageToo(): void
    {
        $library = new PublicId();

        $this->folders()->make($library);

        self::assertSame($this->storage . '/podcasts', $this->folders()->root()->toString());
        self::assertDirectoryIsWritable($this->storage . '/podcasts/' . $library->toString());
        self::assertEquals([$library], $this->folders()->all());
    }

    public function testAFolderThatIsThereAlreadyIsNotTakenOver(): void
    {
        $library = new PublicId();
        $this->folders()->make($library);

        $this->expectException(KeptLibraryFolderException::class);
        $this->folders()->make($library);
    }

    public function testStorageThatTakesNoFolderIsNamed(): void
    {
        new Filesystem()->dumpFile($this->storage . '/podcasts', 'a file in the place of the folder');
        $library = new PublicId();

        $this->expectException(KeptLibraryFolderException::class);
        $this->expectExceptionMessage(sprintf('The server cannot make the folder %s/podcasts/%s.', $this->storage, $library->toString()));
        $this->folders()->make($library);
    }

    public function testOnlyFoldersNamedByAPublicIdCount(): void
    {
        $library = new PublicId();
        $this->folders()->make($library);
        $root = $this->storage . '/podcasts/';
        new Filesystem()->mkdir([$root . 'lost+found', $root . 'public-id-of-22-letters']);
        new Filesystem()->dumpFile($root . new PublicId()->toString(), 'a file');
        new Filesystem()->symlink($this->base . '/media', $root . new PublicId()->toString());

        self::assertEquals([$library], $this->folders()->all());
    }

    public function testNoStorageYetHasNoFolders(): void
    {
        self::assertSame([], $this->folders()->all());
        $this->folders()->remove(new PublicId());
        self::assertDirectoryDoesNotExist($this->storage);
    }

    public function testALibrarysFolderGoesWithEverythingInItAndLinksGoAsLinks(): void
    {
        [$library, $other] = [new PublicId(), new PublicId()];
        $this->folders()->make($library);
        $this->folders()->make($other);
        $folder = $this->storage . '/podcasts/' . $library->toString();
        foreach (range(1, 45) as $number) {
            new Filesystem()->dumpFile("{$folder}/Harbour Talk/2026/{$number}.mp3", 'episode');
        }
        new Filesystem()->dumpFile($folder . '/.hidden', 'a file that lists leave out');
        new Filesystem()->symlink($this->base . '/media', $folder . '/Harbour Talk/linked folder');
        new Filesystem()->symlink($this->base . '/media/Harbour Talk/01.mp3', $folder . '/linked file.mp3');
        new Filesystem()->symlink($this->base . '/nowhere', $folder . '/broken link');
        $pauses = 0;

        $this->folders($pauses)->remove($library);

        self::assertDirectoryDoesNotExist($folder);
        self::assertStringEqualsFile($this->base . '/media/Harbour Talk/01.mp3', 'an episode of the household');
        self::assertEquals([$other], $this->folders()->all());
        self::assertGreaterThanOrEqual(3, $pauses, 'The worker answers others after every 20 files.');
    }

    public function testALinkInThePlaceOfALibrarysFolderStaysWithWhatItLeadsTo(): void
    {
        $library = new PublicId();
        new Filesystem()->symlink($this->base . '/media', $this->storage . '/podcasts/' . $library->toString());

        $this->folders()->remove($library);

        self::assertFileExists($this->base . '/media/Harbour Talk/01.mp3');
        self::assertTrue(is_link($this->storage . '/podcasts/' . $library->toString()));
    }

    public function testALinkInThePlaceOfTheFolderOfAllIsNotFollowed(): void
    {
        $library = new PublicId();
        new Filesystem()->dumpFile($this->base . '/elsewhere/' . $library->toString() . '/01.mp3', 'an episode');
        new Filesystem()->symlink($this->base . '/elsewhere', $this->storage . '/podcasts');

        self::assertSame([], $this->folders()->all());
        $this->folders()->remove($library);
        self::assertFileExists($this->base . '/elsewhere/' . $library->toString() . '/01.mp3');

        $this->expectException(KeptLibraryFolderException::class);
        $this->folders()->make(new PublicId());
    }

    private function folders(int &$pauses = 0): KeptLibraryFolders
    {
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(static function () use (&$pauses): void {
            ++$pauses;
        });

        return new KeptLibraryFolders($this->storage . '/', $sleeper);
    }
}
