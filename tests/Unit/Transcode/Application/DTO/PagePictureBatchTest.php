<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\DTO;

use App\Transcode\Application\DTO\PagePictureBatch;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PagePictureBatchTest extends TestCase
{
    private const string HASH = '0123456789abcdef';

    #[DataProvider('pages')]
    public function testAPageBelongsToOneBatchOfEight(int $page, int $first, int $last, ?int $next): void
    {
        $batch = PagePictureBatch::around('/media/a.pdf', self::HASH, 44, $page, 1600);

        self::assertSame([$first, $last, $page], [$batch->firstPage, $batch->lastPage, $batch->requestedPage]);
        self::assertSame(self::HASH . '-1600-' . $first, $batch->key());
        self::assertSame($next, $batch->following(44)?->firstPage);
        self::assertNull($batch->following(44)?->requestedPage, 'Nobody waits for the batch ahead.');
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

    /** @param array<string, int|string|null> $change */
    #[DataProvider('impossible')]
    public function testABatchThatCannotBeDrawnIsRefused(array $change): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PagePictureBatch(...[...['sourcePath' => '/media/a.pdf', 'sourceHash' => self::HASH, 'width' => 1600, 'firstPage' => 9, 'lastPage' => 16, 'requestedPage' => 9], ...$change]);
    }

    /** @return iterable<string, array{array<string, int|string|null>}> */
    public static function impossible(): iterable
    {
        yield 'a width that is not offered' => [['width' => 1601]];
        yield 'a digest that could leave its folder' => [['sourceHash' => '../../../../etc/']];
        yield 'a relative path' => [['sourcePath' => 'a.pdf']];
        yield 'a start inside another batch' => [['firstPage' => 10, 'requestedPage' => null]];
        yield 'nine pages' => [['lastPage' => 17]];
        yield 'a requested page outside' => [['requestedPage' => 17]];
    }
}
