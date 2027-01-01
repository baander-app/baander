<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Book;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Tests\Unit\Transcode\Infrastructure\PagePicture\InMemoryPagePictureBatches;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\BookBusyException;
use App\Transcode\Application\Port\Document\BookFailedException;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Infrastructure\Book\PreparedBooks;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;
use App\Transcode\Infrastructure\PagePicture\BatchWait;
use App\Transcode\Infrastructure\PagePicture\WaitingClient;
use App\Transcode\Infrastructure\Storage\PreparedBookFiles;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RequestStack;

final class PreparedBooksTest extends TestCase
{
    private const string KEY = '0123456789abcdef';

    private string $storage;
    private PreparedBookFiles $files;
    private InMemoryPagePictureBatches $batches;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/baander-books-' . bin2hex(random_bytes(8));
        mkdir($this->storage);
        $this->files = new PreparedBookFiles(self::createStub(SystemSettingsPortInterface::class), $this->storage);
        $this->batches = new InMemoryPagePictureBatches();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->storage);
    }

    public function testTheFirstReaderWaitsForTheBookAndTheNextOneDoesNot(): void
    {
        $looks = 0;
        $this->batches->beforeWatch = function () use (&$looks): void {
            if (++$looks === 2) {
                $this->prepare();
            }
        };

        $this->books()->open(self::source());
        self::assertSame([self::KEY . '-book-1'], array_keys($this->batches->works));

        $this->batches->works = [];
        $this->books()->open(self::source());
        self::assertSame([], $this->batches->works);
    }

    #[DataProvider('files')]
    public function testAFileComesWithItsMediaType(string $name, string $type): void
    {
        $this->prepare();

        $file = $this->books()->file(self::source(), $name);

        self::assertSame([$type, $name], [$file?->mediaType, file_get_contents((string) $file?->path)]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function files(): iterable
    {
        yield 'a section' => ['1.xhtml', 'application/xhtml+xml'];
        yield 'a style' => ['s/1.css', 'text/css'];
        yield 'a picture' => ['r/1.jpg', 'image/jpeg'];
        yield 'a font' => ['r/12.woff2', 'font/woff2'];
    }

    #[DataProvider('names')]
    public function testANameThatIsNoneOfTheBookIsNoFile(string $name): void
    {
        $this->prepare();
        file_put_contents($this->storage . '/secret.xhtml', 'secret');

        self::assertNull($this->books()->file(self::source(), $name));
        self::assertSame([], $this->batches->works);
    }

    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        yield 'no such section' => ['2.xhtml'];
        yield 'a way out' => ['../../../secret.xhtml'];
        yield 'a way out through a folder' => ['r/../../../../secret.xhtml'];
        yield 'an absolute path' => ['/etc/passwd'];
        yield 'a folder' => ['r'];
        yield 'another extension' => ['r/1.html'];
        yield 'a line after the name' => ["1.xhtml\n"];
        yield 'nothing' => [''];
    }

    public function testABookThatTheCacheLostIsPreparedAgainForItsNextFile(): void
    {
        $this->prepare();
        $this->files->clear();
        $this->batches->beforeWatch = fn () => $this->prepare();

        self::assertNotNull($this->books()->file(self::source(), 's/1.css'));
    }

    public function testAFailureEndsTheWaitWithItsReason(): void
    {
        $looks = 0;
        $this->batches->beforeWatch = function () use (&$looks): void {
            if (++$looks === 2) {
                $batch = PagePictureBatch::ofBook(self::source());
                $this->batches->works[$batch->key()] = new PagePictureWork($batch, 1, true, DocumentOutcome::Encrypted);
            }
        };

        try {
            $this->books()->open(self::source());
            self::fail('The book was never prepared.');
        } catch (BookFailedException $failure) {
            self::assertSame(DocumentOutcome::Encrypted, $failure->outcome);
        }
    }

    public function testAReaderDoesNotWaitForeverAndTheBookStaysQueued(): void
    {
        try {
            $this->books(waitSeconds: 0.1)->open(self::source());
            self::fail('No worker prepared the book.');
        } catch (BookBusyException) {
            self::assertArrayHasKey(self::KEY . '-book-1', $this->batches->works);
        }
    }

    private function prepare(): void
    {
        $prepared = $this->storage . '/prepared';
        mkdir($prepared . '/s', recursive: true);
        mkdir($prepared . '/r');
        foreach (['1.xhtml', 's/1.css', 'r/1.jpg', 'r/12.woff2'] as $name) {
            file_put_contents($prepared . '/' . $name, $name);
        }
        $this->files->publish(self::source(), $prepared);
        new Filesystem()->remove($prepared);
    }

    private function books(float $waitSeconds = 5.0): PreparedBooks
    {
        $database = new PooledDatabase(self::createStub(EntityManagerInterface::class), self::createStub(Connection::class), new EventManager(), new Swoole());

        $client = new WaitingClient(new RequestStack(), new HttpServer(self::createStub(HttpServerConfiguration::class)));

        return new PreparedBooks($this->files, new BatchWait($this->batches, $database, $client, $waitSeconds, 0.0));
    }

    private static function source(): DocumentSource
    {
        return new DocumentSource('/media/a.epub', self::KEY, 1000, 1_798_500_000);
    }
}
