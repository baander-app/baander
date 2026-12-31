<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Storage;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Infrastructure\Storage\PreparedBookFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PreparedBookFilesTest extends TestCase
{
    private const int MIB = 1024 ** 2;

    private string $storage;
    private PreparedBookFiles $files;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/baander-book-files-' . bin2hex(random_bytes(8));
        mkdir($this->storage);
        $this->files = new PreparedBookFiles(self::createConfiguredStub(SystemSettingsPortInterface::class, ['get' => 1]), $this->storage);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->storage);
    }

    public function testABookIsThereAsAWholeUnderTheDigestOfItsFileAndTheVersionOfTheRules(): void
    {
        self::assertNull($this->files->read(self::source('a')));

        $folder = $this->publish('a', 10);

        self::assertSame($this->storage . '/prepared-books/aa/' . str_repeat('a', 16) . '-1', $folder);
        self::assertSame(10, filesize($folder . '/r/1.jpg'));
        self::assertNull($this->files->read(self::source('b')));
    }

    public function testABookThatIsThereStaysWhenAnotherJobPreparedItToo(): void
    {
        $this->publish('a', 10);

        self::assertSame(10, filesize($this->publish('a', 20) . '/r/1.jpg'));
    }

    public function testAReadingRenewsTheMarkOnceAnHour(): void
    {
        $folder = $this->publish('a', 1);
        [$recent, $old] = [time() - 1800, time() - 7200];

        touch($folder, $recent);
        $this->files->read(self::source('a'));
        clearstatcache();
        self::assertSame($recent, filemtime($folder));

        touch($folder, $old);
        $this->files->read(self::source('a'));
        clearstatcache();
        self::assertEqualsWithDelta(time(), filemtime($folder), 5);
    }

    public function testPastTheLimitWholeBooksGoThoseUnreadForLongestFirst(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $age => $book) {
            touch($this->publish($book, 255 * self::MIB), time() - 600 + $age);
        }
        // The first one was read again after the others were.
        touch((string) $this->files->read(self::source('a')), time());
        $sent = fopen($this->files->read(self::source('b')) . '/1.xhtml', 'rb');

        $this->files->evict();
        self::assertSame(4, $this->files->usage()->books, 'Below the limit of 1 GiB nothing goes.');
        touch($this->publish('e', 5 * self::MIB), time() - 590);
        $this->files->evict();

        // 90 percent of the limit hold three of the large ones.
        self::assertSame([true, false, true, true, true], array_map(fn (string $book): bool => $this->files->read(self::source($book)) !== null, ['a', 'b', 'c', 'd', 'e']));
        self::assertSame('section', fread($sent, 7), 'A response that sends a file is not disturbed.');
        fclose($sent);
        self::assertSame([], glob($this->storage . '/prepared-books/leaving-*'));
    }

    public function testABookLargerThanTheLimitStaysForTheReaderWhoOpenedIt(): void
    {
        touch($this->publish('a', 1), time() - 60);
        $this->publish('b', 1025 * self::MIB);

        $this->files->evict();

        self::assertNull($this->files->read(self::source('a')));
        self::assertNotNull($this->files->read(self::source('b')));
    }

    public function testBooksOfAnotherVersionAndWhatADeadJobLeftGo(): void
    {
        $this->publish('a', 1);
        mkdir($this->storage . '/prepared-books/bb/' . str_repeat('b', 16) . '-0', recursive: true);
        mkdir($this->storage . '/prepared-books/leaving-1/r', recursive: true);

        $this->files->evict();

        self::assertSame([$this->storage . '/prepared-books/aa'], glob($this->storage . '/prepared-books/*'));
    }

    public function testClearingEmptiesTheFolderAndSaysWhatWasThere(): void
    {
        $this->publish('a', 10);
        $this->publish('b', 20);

        $cleared = $this->files->clear();

        self::assertSame([2, 30 + 2 * strlen('section'), 1024 * self::MIB], [$cleared->books, $cleared->bytes, $cleared->limitBytes]);
        self::assertSame([0, 0], [$this->files->usage()->books, $this->files->usage()->bytes]);
        self::assertSame([], glob($this->storage . '/prepared-books/*'));
    }

    /** @param int $bytes of a picture, which are not written */
    private function publish(string $book, int $bytes): string
    {
        $prepared = $this->storage . '/prepared-' . $book;
        mkdir($prepared . '/r', recursive: true);
        file_put_contents($prepared . '/1.xhtml', 'section');
        $picture = fopen($prepared . '/r/1.jpg', 'xb');
        ftruncate($picture, $bytes);
        fclose($picture);
        $this->files->publish(self::source($book), $prepared);
        new Filesystem()->remove($prepared);

        return (string) $this->files->read(self::source($book));
    }

    private static function source(string $book): DocumentSource
    {
        return new DocumentSource('/media/' . $book . '.epub', str_repeat($book, 16), 1000, 1_798_500_000);
    }
}
