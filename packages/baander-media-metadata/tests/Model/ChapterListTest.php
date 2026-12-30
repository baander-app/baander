<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests\Model;

use Baander\MediaMetadata\Model\Chapter;
use Baander\MediaMetadata\Model\ChapterList;
use PHPUnit\Framework\TestCase;

final class ChapterListTest extends TestCase
{
    public function testAChapterWithoutAnEndEndsWhereTheNextOneBegins(): void
    {
        $list = new ChapterList();
        $list->add('Lamp Room', 9.0);
        $list->add('Harbour', 0.0);
        $list->add('Ferry', 4.0, 8.0);

        self::assertEquals([new Chapter('Harbour', 0.0, 4.0), new Chapter('Ferry', 4.0, 8.0), new Chapter('Lamp Room', 9.0, INF)], $list->chapters());
    }

    public function testTimesThatNoRecordingReachesAreLeftOut(): void
    {
        $list = new ChapterList();
        foreach ([[-1.0, 5.0], [3_600_000.0, INF], [9.2e18, INF], [NAN, INF], [5.0, 4.0]] as [$start, $end]) {
            self::assertTrue($list->add('', $start, $end), 'The chapters after it still count.');
        }
        $list->add('The last hour', 3_599_000.0, 1e15);

        self::assertEquals([new Chapter('The last hour', 3_599_000.0, INF)], $list->chapters());
    }

    public function testTheListEndsAtTenThousandChapters(): void
    {
        $list = new ChapterList();
        for ($index = 0; $list->add('', (float) $index); ++$index) {
            self::assertLessThan(10_000, $index);
        }

        self::assertCount(10_000, $list->chapters());
    }

    public function testTitlesAreCutAndTogetherStayWithinOneMebibyte(): void
    {
        $list = new ChapterList();
        for ($index = 0; $list->add(str_repeat('å', 600), (float) $index); ++$index) {
            self::assertLessThan(2_000, $index);
        }

        self::assertSame(str_repeat('å', 500), $list->chapters()[0]->title);
        self::assertCount(1_048, $list->chapters());
    }
}
