<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Application\Port\Document\PagePictureFailedException;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;
use App\Transcode\Infrastructure\PagePicture\BatchWait;
use App\Transcode\Infrastructure\PagePicture\PagePictures;
use App\Transcode\Infrastructure\PagePicture\PageWordsFile;
use App\Transcode\Infrastructure\PagePicture\WaitingClient;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RequestStack;

final class PagePicturesTest extends TestCase
{
    private const string KEY = '0123456789abcdef';
    private const int PAGES = 20;

    private string $storage;
    private PagePictureFiles $files;
    private InMemoryPagePictureBatches $batches;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/baander-pages-' . bin2hex(random_bytes(8));
        mkdir($this->storage);
        $this->files = new PagePictureFiles(self::createStub(SystemSettingsPortInterface::class), $this->storage);
        $this->batches = new InMemoryPagePictureBatches();
        $this->drawAt(240, self::PAGES, ...range(1, self::PAGES));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->storage);
    }

    public function testAReaderGetsThePageAsSoonAsItIsDrawnWhileTheRestOfTheBatchIsStillDue(): void
    {
        $awaited = [];
        $this->batches->beforeWatch = $this->afterLooks(3, function () use (&$awaited): void {
            $awaited = array_values($this->batches->waiting[self::KEY . '-1600-9']);
            $this->draw(12);
        });

        self::assertStringEndsWith('/1600/12.jpg', $this->page(12));

        self::assertSame([12], $awaited);
        self::assertSame([self::KEY . '-1600-9'], array_keys($this->batches->works));
        self::assertSame([], $this->batches->waiting[self::KEY . '-1600-9'], 'A reader who has the page waits no more.');
    }

    public function testAPageThatIsThereNeedsNoBatch(): void
    {
        $this->draw(12);

        $this->page(12);

        self::assertSame([], $this->batches->works);
    }

    public function testTheWordsOfAPageAreWaitedForAndReadLikeItsPicture(): void
    {
        $words = [['text' => 'klima-', 'box' => [1, 2, 3, 4], 'line' => 0, 'block' => 0]];
        $this->batches->beforeWatch = $this->afterLooks(3, fn () => $this->keepWords(12, $words));

        self::assertSame($words, $this->pictures()->words(self::source(), self::PAGES, 12));
        self::assertSame([self::KEY . '-words-1'], array_keys($this->batches->works));

        $this->batches->works = [];
        $this->keepWords(13, []);
        self::assertSame([], $this->pictures()->words(self::source(), self::PAGES, 13), 'A page without words is there, and nothing is queued for it.');
        self::assertSame([], $this->batches->works);
    }

    public function testWordsThatCannotBeReadEndTheWait(): void
    {
        $this->batches->beforeWatch = $this->afterLooks(2, function (): void {
            $batch = PagePictureBatch::around(self::source(), self::PAGES, 12, null);
            $this->batches->works[$batch->key()] = new PagePictureWork($batch, 1, true, DocumentOutcome::LimitReached);
        });

        $this->expectException(PagePictureFailedException::class);
        $this->pictures()->words(self::source(), self::PAGES, 12);
    }

    public function testAPageThatSomebodyReadsBringsTheSmallPicturesAroundIt(): void
    {
        $pages = 1000;
        $this->drawAt(1600, $pages, 500, 990);

        $this->pictures()->page(self::source(), $pages, 500, 1600);

        self::assertSame([481, 505, 529, 553, 577, 601, 625, 649, 673, 697], $this->queued(), 'From the page on, and not the whole file at once.');
        self::assertSame([], array_filter($this->batches->waiting), 'Nobody waits for them.');

        $this->batches->works = [];
        $this->pictures()->page(self::source(), $pages, 990, 1600);
        self::assertSame([985, 961, 937, 913, 889, 865, 841, 817, 793, 769], $this->queued());
    }

    public function testNothingIsQueuedForAnOverviewAlone(): void
    {
        $this->drawAt(240, 100, 30);

        $this->pictures()->page(self::source(), 100, 30, 240);

        self::assertSame([], $this->batches->works);
    }

    /** @param list<string> $ahead */
    #[DataProvider('lastPages')]
    public function testTheLastTwoPagesOfABatchBringTheNextOneWithoutAWait(int $page, array $ahead): void
    {
        $this->draw($page);

        $this->page($page);

        self::assertSame($ahead, array_keys($this->batches->works));
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function lastPages(): iterable
    {
        yield 'the third from the end' => [6, []];
        yield 'the last but one' => [7, [self::KEY . '-1600-9']];
        yield 'the last' => [16, [self::KEY . '-1600-17']];
        yield 'the last of the file' => [20, []];
    }

    public function testABatchAheadThatIsDrawnIsNotQueuedAgain(): void
    {
        $this->draw(8, ...range(9, 16));

        $this->page(8);

        self::assertSame([], $this->batches->works);
    }

    public function testAnEarlierFailureIsTriedOnceMoreFromThePageThatIsAskedFor(): void
    {
        $this->failBatch(9, DocumentOutcome::LimitReached);
        $awaited = [];
        $this->batches->beforeWatch = $this->afterLooks(3, function () use (&$awaited): void {
            $awaited = array_values($this->batches->waiting[self::KEY . '-1600-9']);
            $this->draw(14);
        });

        self::assertStringEndsWith('/14.jpg', $this->page(14));

        self::assertFalse($this->batches->works[self::KEY . '-1600-9']->failed);
        self::assertSame([14], $awaited);
    }

    public function testAFailureThatComesWhileAReaderWaitsEndsTheWaitWithItsReason(): void
    {
        $this->batches->beforeWatch = $this->afterLooks(3, fn () => $this->failBatch(9, DocumentOutcome::LimitReached));

        try {
            $this->page(12);
            self::fail('The page was never drawn.');
        } catch (PagePictureFailedException $failure) {
            self::assertSame(DocumentOutcome::LimitReached, $failure->outcome);
            self::assertSame([], $this->batches->waiting[self::KEY . '-1600-9'], 'The next reader begins with a page of their own.');
        }
    }

    public function testAPageThatWasDrawnBeforeItsBatchFailedIsServed(): void
    {
        $this->batches->beforeWatch = $this->afterLooks(3, function (): void {
            $this->draw(12);
            $this->failBatch(9, DocumentOutcome::LimitReached);
        });

        self::assertStringEndsWith('/12.jpg', $this->page(12));
    }

    public function testAPageThatLeftTheCacheWhileAReaderWaitedIsQueuedAgain(): void
    {
        $this->batches->beforeWatch = $this->afterLooks(3, function (): void {
            $this->batches->works = [];
            $this->batches->beforeWatch = $this->afterLooks(2, fn () => $this->draw(12));
        });

        self::assertStringEndsWith('/12.jpg', $this->page(12));

        self::assertArrayHasKey(self::KEY . '-1600-9', $this->batches->works);
    }

    public function testAReaderDoesNotWaitForeverAndTheBatchStaysQueued(): void
    {
        try {
            $this->pictures(waitSeconds: 0.1)->page(self::source(), self::PAGES, 12, 1600);
            self::fail('No worker drew the page.');
        } catch (PagePictureBusyException) {
            self::assertArrayHasKey(self::KEY . '-1600-9', $this->batches->works);
            self::assertSame([12], array_values($this->batches->waiting[self::KEY . '-1600-9']), 'The client asks again soon.');
        }
    }

    public function testAReaderLooksAtTheQueueLessOftenThanForTheFile(): void
    {
        $looks = 0;
        $this->batches->beforeWatch = static function () use (&$looks): void {
            ++$looks;
        };

        try {
            $this->pictures(waitSeconds: 0.3, lookSeconds: 0.2)->page(self::source(), self::PAGES, 12, 1600);
            self::fail('No worker drew the page.');
        } catch (PagePictureBusyException) {
            self::assertLessThanOrEqual(2, $looks, 'The file is looked for six times.');
        }
    }

    #[DataProvider('impossible')]
    public function testOnlyPagesOfTheFileAndTheOfferedWidthsAreDrawn(int $page, int $width): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->pictures()->page(self::source(), self::PAGES, $page, $width);
    }

    /** @return iterable<string, array{int, int}> */
    public static function impossible(): iterable
    {
        yield 'page 0' => [0, 1600];
        yield 'a page past the end' => [self::PAGES + 1, 1600];
        yield 'another width' => [1, 800];
    }

    private function pictures(float $waitSeconds = 5.0, float $lookSeconds = 0.0): PagePictures
    {
        $database = new PooledDatabase(self::createStub(EntityManagerInterface::class), self::createStub(Connection::class), new EventManager(), new Swoole());

        $client = new WaitingClient(new RequestStack(), new HttpServer(self::createStub(HttpServerConfiguration::class)));

        return new PagePictures($this->files, $this->batches, new BatchWait($this->batches, $database, $client, $waitSeconds, $lookSeconds));
    }

    private static function source(): DocumentSource
    {
        return new DocumentSource('/media/a.pdf', self::KEY, 1000, 1_798_500_000);
    }

    private function page(int $page): string
    {
        return $this->pictures()->page(self::source(), self::PAGES, $page, 1600);
    }

    /** @param list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> $words */
    private function keepWords(int $page, array $words): void
    {
        $file = $this->files->scratch('words') . '/' . $page;
        PageWordsFile::write($file, $words);
        $this->files->publish(PagePictureBatch::around(self::source(), self::PAGES, $page, null), $page, $file);
    }

    /** @return list<int> the first pages of the batches in the queue, in their order */
    private function queued(): array
    {
        return array_values(array_map(static fn (PagePictureWork $work): int => $work->batch->firstPage, $this->batches->works));
    }

    private function draw(int ...$pages): void
    {
        $this->drawAt(1600, self::PAGES, ...$pages);
    }

    private function drawAt(int $width, int $pageCount, int ...$pages): void
    {
        $scratch = $this->files->scratch('test');
        foreach ($pages as $page) {
            file_put_contents($scratch . '/' . $page, 'picture');
            $this->files->publish(PagePictureBatch::around(self::source(), $pageCount, $page, $width), $page, $scratch . '/' . $page);
        }
    }

    private function failBatch(int $first, DocumentOutcome $outcome): void
    {
        $batch = PagePictureBatch::around(self::source(), self::PAGES, $first, 1600);
        $this->batches->admit($batch);
        $claim = $this->batches->claim($batch->key(), new MediaWorkerIdentity('baander.app:test', str_repeat('a', 32), 'media', 1));
        self::assertNotNull($claim);
        $this->batches->fail($claim, $outcome);
    }

    /** Runs the action before the given look of a reader at the queue. */
    private function afterLooks(int $looks, callable $action): \Closure
    {
        return static function () use (&$looks, $action): void {
            if (--$looks === 0) {
                $action();
            }
        };
    }
}
