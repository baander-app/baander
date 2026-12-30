<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests\Model;

use Baander\MediaMetadata\Model\Chapter;
use PHPUnit\Framework\TestCase;

final class ChapterTest extends TestCase
{
    public function testChaptersComeInTheOrderOfTimeAndEndWithTheFile(): void
    {
        $chapters = Chapter::within([
            new Chapter('Lamp Room', 9.0, 15.0),
            new Chapter('Behind the end', 12.0, 15.0),
            new Chapter('Harbour', 0.0, 4.0),
            new Chapter('A blink', 4.0, 4.09),
            new Chapter('Ferry', 4.0, 9.0),
            new Chapter('Backwards', 8.0, 7.0),
        ], 12.0);

        self::assertEquals([new Chapter('Harbour', 0.0, 4.0), new Chapter('Ferry', 4.0, 9.0), new Chapter('Lamp Room', 9.0, 12.0)], $chapters);
    }

    public function testAnOpenEndIsThatOfTheFile(): void
    {
        $chapters = [new Chapter('Harbour', 0.0, 4.0), new Chapter('Ferry', 4.0, INF)];

        self::assertSame(12.0, Chapter::within($chapters, 12.0)[1]->endSeconds);
        self::assertEquals($chapters, Chapter::within($chapters, INF));
    }
}
