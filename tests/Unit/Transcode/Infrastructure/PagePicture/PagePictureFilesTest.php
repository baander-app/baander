<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\Port\Document\PagePictureSource;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PagePictureFilesTest extends TestCase
{
    private const int MIB = 1024 ** 2;

    private string $storage;
    private PagePictureFiles $files;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/baander-page-files-' . bin2hex(random_bytes(8));
        mkdir($this->storage);
        $this->files = new PagePictureFiles(self::createConfiguredStub(SystemSettingsPortInterface::class, ['get' => 1]), $this->storage);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->storage);
    }

    public function testAPublishedPictureIsFoundByTheDigestOfItsFile(): void
    {
        $batch = self::batch();
        self::assertNull($this->files->read($batch, 9));

        $this->publish($batch, 9, 'picture');

        $picture = $this->files->read($batch, 9);
        self::assertSame($this->storage . '/page-pictures/01/0123456789abcdef/1600/9.jpg', $picture);
        self::assertSame('picture', file_get_contents((string) $picture));
        self::assertSame($picture, $this->files->read(self::batch(path: '/media/copy.pdf'), 9), 'A second copy of the file has the same pictures.');
        self::assertNull($this->files->read($batch, 10));
        self::assertNull($this->files->read(self::batch(width: 2400), 9));
    }

    public function testAReadingRenewsTheMarkOnceAnHour(): void
    {
        $this->publish(self::batch(), 9, 'picture');
        $picture = (string) $this->files->read(self::batch(), 9);
        [$recent, $old] = [time() - 1800, time() - 7200];

        touch($picture, $recent);
        $this->files->read(self::batch(), 9);
        clearstatcache();
        self::assertSame($recent, filemtime($picture));

        touch($picture, $old);
        $this->files->read(self::batch(), 9);
        clearstatcache();
        self::assertEqualsWithDelta(time(), filemtime($picture), 5);
    }

    public function testPastTheLimitThePagesUnreadForLongestGoAndAReaderOfOneIsNotDisturbed(): void
    {
        $batch = self::batch();
        foreach (range(9, 16) as $age => $page) {
            $this->publish($batch, $page, 'page ' . $page);
            $this->grow($batch, $page, 128 * self::MIB);
            touch((string) $this->files->read($batch, $page), time() - 600 + $age);
        }
        // The first page was read again after the others were.
        touch((string) $this->files->read($batch, 9), time());
        $sent = fopen((string) $this->files->read($batch, 10), 'rb');

        $this->files->evict();
        self::assertSame(1024 * self::MIB, $this->files->usage()->bytes, 'At the limit of 1 GiB nothing goes.');
        $this->grow($batch, 16, 129 * self::MIB);
        touch((string) $this->files->read($batch, 16), time() - 590);
        $this->files->evict();

        // 90 percent of the limit hold seven pages.
        self::assertFalse($this->files->holds($batch, 10));
        self::assertSame(7, $this->files->usage()->pages);
        self::assertSame('page 10', fread($sent, 7));
        fclose($sent);
    }

    public function testWordsLieBesideThePicturesAndCountTowardTheSameLimit(): void
    {
        $words = new PagePictureBatch(self::batch()->source, null, 1, 50, 9);
        $this->publish(self::batch(), 9, 'four');
        $this->publish($words, 9, 'words!');

        self::assertSame($this->storage . '/page-pictures/01/0123456789abcdef/words/9.json.gz', $this->files->read($words, 9));
        self::assertSame([1, 10], [$this->files->usage()->pages, $this->files->usage()->bytes]);
        $this->files->clear();
        self::assertFalse($this->files->holds($words, 9));
    }

    public function testClearingEmptiesTheFolderAndSaysWhatWasThere(): void
    {
        $this->publish(self::batch(), 9, 'four');
        $this->publish(self::batch(), 10, 'sixsix');

        $cleared = $this->files->clear();

        self::assertSame([2, 10, 1024 * self::MIB], [$cleared->pages, $cleared->bytes, $cleared->limitBytes]);
        self::assertSame([0, 0], [$this->files->usage()->pages, $this->files->usage()->bytes]);
        self::assertFileDoesNotExist($this->storage . '/page-pictures/01/0123456789abcdef');
        $this->publish(self::batch(), 9, 'again');
        self::assertTrue($this->files->holds(self::batch(), 9));
    }

    public function testAScratchFolderStartsEmptyAndTakesTheLeftoversOfDeadWorkersAlong(): void
    {
        $dead = $this->files->scratch('dead');
        file_put_contents($dead . '/page-1.jpg', 'half');

        $scratch = $this->files->scratch('batch');

        self::assertSame(['.', '..'], scandir($scratch));
        self::assertDirectoryDoesNotExist($dead);
        self::assertSame(0, $this->files->usage()->pages, 'Scratch files are no pictures.');
        $this->files->removeScratch();
        self::assertDirectoryDoesNotExist(dirname($scratch));
    }

    private function publish(PagePictureBatch $batch, int $page, string $contents): void
    {
        $file = $this->files->scratch('batch') . '/page.jpg';
        file_put_contents($file, $contents);
        $this->files->publish($batch, $page, $file);
        self::assertFileDoesNotExist($file);
    }

    /** Makes a picture count as large without writing the bytes. */
    private function grow(PagePictureBatch $batch, int $page, int $bytes): void
    {
        $file = fopen((string) $this->files->read($batch, $page), 'r+b');
        ftruncate($file, $bytes);
        fclose($file);
    }

    private static function batch(string $path = '/media/a.pdf', int $width = 1600): PagePictureBatch
    {
        return new PagePictureBatch(new PagePictureSource($path, '0123456789abcdef', 1000, 1_798_500_000), $width, 9, 16, 9);
    }
}
