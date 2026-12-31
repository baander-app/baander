<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Pdf;

use App\Transcode\Application\Port\Document\PageWordsInterface;
use App\Transcode\Infrastructure\Pdf\RecognizedWords;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecognizedWordsTest extends TestCase
{
    private const string HEADING = "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n";

    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'baander-words-');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function testWordsHaveTheirPlaceTheirLineAndTheirParagraph(): void
    {
        $words = $this->read([
            "1\t1\t0\t0\t0\t0\t0\t0\t1000\t2000\t-1\t",
            "2\t1\t1\t0\t0\t0\t100\t200\t300\t100\t-1\t",
            "5\t1\t1\t1\t1\t1\t100\t200\t150\t20\t96.5\tRødgrød",
            "5\t1\t1\t1\t1\t2\t260\t200\t50\t20\t91\tmed",
            "5\t1\t1\t1\t2\t1\t100\t240\t120\t20\t90.2\tfløde",
            "5\t1\t1\t2\t1\t1\t100\t300\t120\t20\t90\tNæste",
            "5\t1\t2\t1\t1\t1\t600\t200\t120\t20\t90\t<b>\"&",
        ]);

        self::assertSame([
            ['text' => 'Rødgrød', 'box' => [1000, 1000, 2500, 1100], 'line' => 0, 'block' => 0],
            ['text' => 'med', 'box' => [2600, 1000, 3100, 1100], 'line' => 0, 'block' => 0],
            ['text' => 'fløde', 'box' => [1000, 1200, 2200, 1300], 'line' => 1, 'block' => 0],
            ['text' => 'Næste', 'box' => [1000, 1500, 2200, 1600], 'line' => 2, 'block' => 1],
            ['text' => '<b>"&', 'box' => [6000, 1000, 7200, 1100], 'line' => 3, 'block' => 2],
        ], $words);
    }

    #[TestWith(["5\t1\t1\t1\t1\t1\t100\t200\t150\t20\t59.9\tusikker"], 'a word the program is not sure of')]
    #[TestWith(["5\t1\t1\t1\t1\t1\t100\t200\t150\t20\t95\t "], 'a blank word')]
    #[TestWith(["5\t1\t1\t1\t1\t1\t100\t200\t150\t20\t95"], 'a row without a text')]
    #[TestWith(["5\t1\t1\t1\t1\t1\t1000\t200\t150\t20\t95\tudenfor"], 'a word beside the picture')]
    #[TestWith(["5\t1\t1\t1\t1\t1\t100\t200\t0\t20\t95\tsmal"], 'a word without a width')]
    #[TestWith(["4\t1\t1\t1\t1\t0\t100\t200\t150\t20\t-1\tlinje"], 'a row for a line')]
    public function testWhatIsNoWordOnThePageIsLeftOut(string $row): void
    {
        self::assertSame([], $this->read([$row]));
    }

    public function testAPageHoldsNoMoreWordsThanAPageOfAFile(): void
    {
        $words = $this->read(array_fill(0, PageWordsInterface::MAX_WORDS + 1, "5\t1\t1\t1\t1\t1\t100\t200\t150\t20\t95\tord"));

        self::assertCount(PageWordsInterface::MAX_WORDS, $words);
    }

    public function testAMissingHeadingIsAFaultOfTheServer(): void
    {
        $this->expectException(RuntimeException::class);

        RecognizedWords::read($this->file, 1000, 2000);
    }

    /**
     * @param list<string> $rows
     *
     * @return list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> of a picture 1,000 pixels wide and 2,000 high
     */
    private function read(array $rows): array
    {
        file_put_contents($this->file, self::HEADING . implode("\n", $rows) . "\n");

        return RecognizedWords::read($this->file, 1000, 2000);
    }
}
