<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\DTO;

use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureRequest;
use App\Transcode\Application\Port\Document\DocumentSource;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PagePictureBatchTest extends TestCase
{
    private const string KEY = '0123456789abcdef';

    #[DataProvider('pages')]
    public function testAPageBelongsToOneBatchOfEight(int $page, int $first, int $last, ?int $next): void
    {
        $batch = PagePictureBatch::around(self::source(), 44, $page, 1600);

        self::assertSame([$first, $last], [$batch->firstPage, $batch->lastPage]);
        self::assertSame(self::KEY . '-1600-' . $first, $batch->key());
        self::assertSame($next, $batch->following(44)?->firstPage);
    }

    /** @return iterable<string, array{int, int, int, int|null}> */
    public static function pages(): iterable
    {
        yield 'the first page' => [1, 1, 8, 9];
        yield 'the last page of a batch' => [8, 1, 8, 9];
        yield 'the first page of the next' => [9, 9, 16, 17];
        yield 'a page in the middle' => [36, 33, 40, 41];
        yield 'the short batch at the end' => [44, 41, 44, null];
    }

    /** @param list<array{int, int}> $batches */
    #[DataProvider('widths')]
    public function testABatchHoldsAsManyPagesAsItsKindAllows(?int $width, string $kind, array $batches): void
    {
        $found = [];
        for ($batch = PagePictureBatch::around(self::source(), 100, 1, $width); $batch !== null; $batch = $batch->following(100)) {
            $found[] = [$batch->firstPage, $batch->lastPage];
            self::assertSame(self::KEY . "-$kind-{$batch->firstPage}", $batch->key());
            foreach (range($batch->firstPage, $batch->lastPage) as $page) {
                self::assertSame($batch->key(), PagePictureBatch::around(self::source(), 100, $page, $width)->key());
            }
        }

        self::assertSame($batches, $found);

        $backwards = [];
        for ($batch = PagePictureBatch::around(self::source(), 100, 100, $width); $batch !== null; $batch = $batch->preceding()) {
            $backwards[] = [$batch->firstPage, $batch->lastPage];
        }
        self::assertSame(array_reverse($batches), $backwards);
    }

    /** @return iterable<string, array{int|null, string, list<array{int, int}>}> */
    public static function widths(): iterable
    {
        yield 'an overview' => [240, '240', [[1, 24], [25, 48], [49, 72], [73, 96], [97, 100]]];
        $eights = array_map(static fn (int $first): array => [$first, min($first + 7, 100)], range(1, 97, 8));
        yield 'a page to read' => [1600, '1600', $eights];
        yield 'an enlarged page' => [2400, '2400', $eights];
        yield 'the words of pages' => [null, 'words', [[1, 50], [51, 100]]];
    }

    public function testABookIsOneBatch(): void
    {
        $book = PagePictureBatch::ofBook(self::source());

        self::assertSame(self::KEY . '-book-1', $book->key());
        self::assertSame(1, preg_match(PagePictureBatch::KEY_PATTERN, $book->key()));
        self::assertTrue(PagePictureBatch::isKeyOfBook($book->key()));
        self::assertFalse(PagePictureBatch::around(self::source(), 1, 1, null)->key() |> PagePictureBatch::isKeyOfBook(...));
    }

    /** @param array<string, DocumentSource|int|bool|null> $change */
    #[DataProvider('impossible')]
    public function testABatchThatCannotBeDrawnIsRefused(array $change): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PagePictureBatch(...[...['source' => self::source(), 'width' => 1600, 'firstPage' => 9, 'lastPage' => 16], ...$change]);
    }

    /** @return iterable<string, array{array<string, DocumentSource|int|bool|null>}> */
    public static function impossible(): iterable
    {
        yield 'a book with pages' => [['width' => null, 'firstPage' => 1, 'lastPage' => 50, 'isBook' => true]];
        yield 'a book with a width' => [['firstPage' => 1, 'lastPage' => 1, 'isBook' => true]];
        yield 'a width that is not offered' => [['width' => 1601]];
        yield 'a digest that could leave its folder' => [['source' => self::source(key: '../../../../etc/')]];
        yield 'a relative path' => [['source' => self::source(path: 'a.pdf')]];
        yield 'a start inside another batch' => [['firstPage' => 10]];
        yield 'nine pages' => [['lastPage' => 17]];
        yield 'the start of a batch of another width' => [['width' => 240]];
        yield 'more small pictures than one job draws' => [['width' => 240, 'firstPage' => 1, 'lastPage' => 25]];
    }

    #[DataProvider('foreignPages')]
    public function testARequestWaitsForAPageOfItsBatch(int $page): void
    {
        $batch = PagePictureBatch::around(self::source(), 44, 9, 1600);

        $this->expectException(InvalidArgumentException::class);

        new PagePictureRequest($batch, $page, 'a');
    }

    /** @return iterable<string, array{int}> */
    public static function foreignPages(): iterable
    {
        yield 'the last one before' => [8];
        yield 'the first one behind' => [17];
    }

    private static function source(string $path = '/media/a.pdf', string $key = self::KEY): DocumentSource
    {
        return new DocumentSource($path, $key, 1000, 1_798_500_000);
    }
}
