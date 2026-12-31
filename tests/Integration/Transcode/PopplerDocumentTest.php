<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Tests\Fixtures\Pdf\SamplePdf;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Application\Port\Document\PdfPageWords;
use App\Transcode\Infrastructure\Pdf\PopplerDocument;
use GdImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/** Runs the image's Poppler and Tesseract under the image's launcher, as a queue worker does. */
final class PopplerDocumentTest extends TestCase
{
    private const array TEXTS = ['alpha', 'LØRDAG (bravo)', 'charlie'];

    /** 170 of them, so that the product of two sides is below what a float can hold. */
    private const string ZEROS = '00000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/baander-poppler-test-' . bin2hex(random_bytes(8));
        mkdir($this->folder . '/pages', 0700, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        self::assertSame([], glob(sys_get_temp_dir() . '/baander-pdf-*'), 'No scratch folder outlives its call.');
    }

    public function testADocumentAnswersItsPagesItsTextAndACover(): void
    {
        $path = $this->pdf(SamplePdf::document(self::TEXTS, 'autumn'));
        $documents = new PopplerDocument();

        $pages = $documents->pages($path);
        $text = $documents->text($path, 3);
        $cover = $documents->cover($path, 1600);

        self::assertSame([DocumentOutcome::Done, DocumentOutcome::Done, DocumentOutcome::Done], [$pages->outcome, $text->outcome, $cover->outcome]);
        self::assertEquals(array_fill(0, 3, new PageSize(595.0, 842.0)), $pages->sizes);
        self::assertSame(self::TEXTS, $text->pages);
        self::assertSame([1600, 2265, IMAGETYPE_JPEG], array_slice((array) getimagesizefromstring($cover->jpeg), 0, 3));
    }

    public function testALinkWithABorderLeavesNoBoxOnThePage(): void
    {
        $link = '/Annots [<< /Type /Annot /Subtype /Link /Rect [100 100 300 200] /Border [0 0 4] /C [1 0 0] >>]';
        $documents = new PopplerDocument();

        self::assertSame(
            sha1($documents->cover($this->pdf(SamplePdf::document(self::TEXTS)), 1600)->jpeg),
            sha1($documents->cover($this->pdf(SamplePdf::document(self::TEXTS, null, $link)), 1600)->jpeg),
        );
    }

    public function testATurnedAndCroppedPageHasTheSizeThatAReaderSees(): void
    {
        $path = $this->pdf(SamplePdf::document(['alpha'], 'autumn', '/CropBox [35 0 595 421] /Rotate 90'));

        self::assertEquals([new PageSize(421.0, 560.0)], new PopplerDocument()->pages($path)->sizes);
        $cover = getimagesizefromstring(new PopplerDocument()->cover($path, 1600)->jpeg);
        self::assertSame([1600, 2129], array_slice((array) $cover, 0, 2));
    }

    #[DataProvider('turns')]
    public function testTheBoxesOfWordsLieOnThePageAsItIsDrawnColumnByColumn(string $pageEntries): void
    {
        $placed = [
            ['Venstre', 60, 700, [1.0, 0.0, 0.0]], ['spalte', 140, 700, [0.0, 0.6, 0.0]], ['nederst', 60, 670, [0.0, 0.0, 1.0]],
            ['Anden', 330, 700, [1.0, 0.0, 1.0]], ['kolonne', 400, 700, [0.0, 0.6, 0.6]], ['slut', 330, 670, [0.6, 0.5, 0.0]],
        ];
        $path = $this->pdf(SamplePdf::placed($placed, $pageEntries));
        $words = $this->words($path, 1, 1)[1];
        $picture = imagecreatefromstring(new PopplerDocument()->cover($path, 1600)->jpeg);
        self::assertNotFalse($picture);

        self::assertSame(array_column($placed, 0), array_column($words, 'text'));
        self::assertSame([0, 0, 1, 2, 2, 3], array_column($words, 'line'));
        self::assertSame([0, 0, 0, 1, 1, 1], array_column($words, 'block'));
        foreach ($words as $index => $word) {
            $ink = self::inkOf($picture, $placed[$index][3]);
            // Thicker by a pixel where the edges of letters are smoothed.
            $reach = max($word['box'][0] - $ink[0], $word['box'][1] - $ink[1], $ink[2] - $word['box'][2], $ink[3] - $word['box'][3]);
            self::assertLessThan(25, $reach, sprintf('The ink of "%s" lies in its box.', $word['text']));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function turns(): iterable
    {
        yield 'upright' => [''];
        foreach ([90, 180, 270] as $turn) {
            yield "turned by $turn degrees" => ["/Rotate $turn"];
            yield "cropped and turned by $turn degrees" => ["/CropBox [40 600 500 800] /Rotate $turn"];
        }
        yield 'cropped' => ['/CropBox [40 600 500 800]'];
    }

    public function testWordsOutsideOfThePageAreLeftOutAndAPageWithoutWordsHasAnEmptyList(): void
    {
        $path = $this->pdf(SamplePdf::placed([['Margen', 10, 820, [0.0, 0.0, 0.0]], ['<b>&amp;', 60, 700, [0.0, 0.0, 0.0]]], '/CropBox [40 600 500 800]'));
        self::assertSame(['<b>&amp;'], array_column($this->words($path, 1, 1)[1], 'text'));

        $pages = $this->words($this->pdf(SamplePdf::document(['en', '', 'tre fire'])), 1, 3);

        self::assertSame([1 => ['en'], 2 => [], 3 => ['tre', 'fire']], array_map(static fn (array $words): array => array_column($words, 'text'), $pages));
    }

    public function testAStopEndsTheReadingOfWords(): void
    {
        $kept = [];

        $outcome = new PopplerDocument()->words(
            $this->pages(3),
            1,
            3,
            $this->folder . '/pages',
            static fn (): bool => false,
            static function (int $page) use (&$kept): void {
                $kept[] = $page;
            },
        );

        self::assertSame([null, []], [$outcome, $kept]);
    }

    #[TestWith([''])]
    #[TestWith(['/CropBox [40 600 500 800]'])]
    public function testTheWordsOfAPictureAreRecognizedWhereTheyAreDrawn(string $pageEntries): void
    {
        $placed = [
            ['Venstre', 60, 700, [0.0, 0.0, 0.0]], ['spalte', 140, 700, [0.0, 0.0, 0.0]], ['Rødgrød', 60, 670, [0.0, 0.0, 0.0]],
            ['Anden', 330, 700, [0.0, 0.0, 0.0]], ['kolonne', 400, 700, [0.0, 0.0, 0.0]], ['fløde', 330, 670, [0.0, 0.0, 0.0]],
        ];
        $path = $this->pdf(SamplePdf::placed($placed, $pageEntries));

        $read = new PopplerDocument()->recognize($path, 1);

        self::assertSame(DocumentOutcome::Done, $read->outcome);
        $stored = array_column($this->words($path, 1, 1)[1], null, 'text');
        self::assertEqualsCanonicalizing(['Venstre', 'spalte', 'Rødgrød', 'Anden', 'kolonne', 'fløde'], array_column($read->words, 'text'));
        foreach ($read->words as $word) {
            foreach ($word['box'] as $edge => $at) {
                // The box of a word in the file reaches as high and low as its font, the recognized one as its letters.
                self::assertEqualsWithDelta($stored[$word['text']]['box'][$edge], $at, $edge % 2 === 0 ? 40 : 350, $word['text']);
            }
        }
    }

    /** Two meters square, which are 15,748 pixels a side at 200 dots per inch; a strip on which Tesseract fails; and sides whose product is zero. */
    #[TestWith(['5669 5669', DocumentOutcome::Done])]
    #[TestWith(['1 100000', DocumentOutcome::LimitReached])]
    #[TestWith(['0.'.self::ZEROS.'1 0.'.self::ZEROS.'1', null])]
    public function testAPageOfAnUnusualSizeEndsWithinTheLimits(string $size, ?DocumentOutcome $expected): void
    {
        $path = $this->pdf(SamplePdf::placed([['Venstre', 60, 700, [0.0, 0.0, 0.0]]], '/MediaBox [0 0 ' . $size . ']'));

        $outcome = new PopplerDocument()->recognize($path, 1)->outcome;

        self::assertContains($outcome, $expected === null ? [DocumentOutcome::Done, DocumentOutcome::Damaged, DocumentOutcome::LimitReached] : [$expected]);
    }

    public function testAPageWithoutWordsHasNoneAndAMissingPageIsDamaged(): void
    {
        $path = $this->pdf(SamplePdf::document(['', 'alpha'], 'autumn'));

        self::assertEquals(new PdfPageWords(DocumentOutcome::Done), new PopplerDocument()->recognize($path, 1));
        self::assertSame(DocumentOutcome::Damaged, new PopplerDocument()->recognize($path, 3)->outcome);
    }

    public function testAPageKeepsItsPlaceWhenAFontMapsAGlyphToAFormFeedOrNul(): void
    {
        $map = "1 begincodespacerange <00> <FF> endcodespacerange 2 beginbfchar <61> <0041000C0042> <62> <004300000044> endbfchar";
        $font = '/Resources << /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode 9 0 R >> >> >>';
        $document = str_replace("xref\n0 8", sprintf("9 0 obj\n<< /Length %d >>\nstream\n%s\nendstream\nendobj\nxref\n0 8", strlen($map), $map), SamplePdf::document(['a', 'b'], null, $font));

        self::assertSame(["A\fB", 'CD'], new PopplerDocument()->text($this->pdf($document), 2)->pages);
    }

    public function testTheTextOfALongDocumentKeepsItsPagesAcrossRuns(): void
    {
        $texts = array_map(static fn (int $page): string => "page $page", range(1, 201));

        self::assertSame($texts, new PopplerDocument()->text($this->pdf(SamplePdf::document($texts)), 201)->pages);
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableDocumentAnswersItsReason(DocumentOutcome $expected, string $document): void
    {
        $path = $this->pdf($document);
        $documents = new PopplerDocument();

        self::assertSame($expected, $documents->pages($path)->outcome);
        self::assertSame($expected, $documents->text($path, 1)->outcome);
        self::assertSame($expected, $documents->cover($path, 1600)->outcome);
        self::assertSame($expected, $documents->draw($path, 1, 1, 1600, $this->folder . '/pages', static fn(array $pages): bool => $pages === []));
        self::assertSame($expected, $documents->words($path, 1, 1, $this->folder . '/pages', static fn (): bool => true, static fn () => self::fail('No page has words.')));
    }

    /** @return iterable<string, array{DocumentOutcome, string}> */
    public static function unreadable(): iterable
    {
        yield 'the first half of a file' => [DocumentOutcome::Damaged, SamplePdf::truncated(self::TEXTS)];
        yield 'an empty file' => [DocumentOutcome::Damaged, ''];
        yield 'a password' => [DocumentOutcome::Encrypted, SamplePdf::encrypted(self::TEXTS, 'winter')];
        yield 'a rights manager' => [DocumentOutcome::Encrypted, str_replace('/Filter /Standard', '/Filter /EBX_HANDLER', SamplePdf::encrypted(self::TEXTS, 'winter'))];
    }

    public function testADocumentThatOnlyForbidsChangesOpens(): void
    {
        self::assertSame(self::TEXTS, new PopplerDocument()->text($this->pdf(SamplePdf::encrypted(self::TEXTS, '')), 3)->pages);
    }

    public function testAPageThatNeedsTooMuchMemoryReachesTheLimitAndTheNextDocumentIsRead(): void
    {
        $documents = new PopplerDocument();
        $tall = $this->pdf(SamplePdf::document(['alpha', 'bravo'], null, '/MediaBox [0 0 100 14400]'));
        $drawn = [];

        self::assertSame(DocumentOutcome::LimitReached, $documents->cover($tall, 1600)->outcome);
        self::assertSame(DocumentOutcome::LimitReached, $documents->draw($tall, 1, 2, 1600, $this->folder . '/pages', static function (array $pages) use (&$drawn): bool {
            $drawn += $pages;

            return true;
        }));
        self::assertSame([], $drawn);
        self::assertSame(DocumentOutcome::Done, $documents->cover($this->pdf(SamplePdf::document(self::TEXTS)), 1600)->outcome);
    }

    public function testACoverThatWouldNotFitInTheHeapOnceDecodedReachesTheLimit(): void
    {
        // 1200 by 64800 pixels: the program has the memory for it, and GD needs 311 MB.
        $tall = $this->pdf(SamplePdf::document(['alpha'], null, '/MediaBox [0 0 100 5400]'));

        $cover = new PopplerDocument()->cover($tall, 1200);

        self::assertSame([DocumentOutcome::LimitReached, 0], [$cover->outcome, strlen($cover->jpeg)]);
    }

    public function testAPageWithTooManyPixelsIsNotHandedOverAsAPicture(): void
    {
        // 1600 by 40000 pixels.
        $tall = $this->pdf(SamplePdf::document(['alpha'], null, '/MediaBox [0 0 100 2500]'));
        $drawn = [];

        $outcome = new PopplerDocument()->draw($tall, 1, 1, 1600, $this->folder . '/pages', static function (array $pages) use (&$drawn): bool {
            $drawn += $pages;

            return true;
        });

        self::assertSame([DocumentOutcome::LimitReached, []], [$outcome, $drawn]);
    }

    public function testARunPastItsTimeReachesTheLimitAndKeepsThePagesItFinished(): void
    {
        $path = $this->pages(200);
        $drawn = [];

        $outcome = new PopplerDocument(1)->draw($path, 1, 200, 2400, $this->folder . '/pages', static function (array $pages) use (&$drawn): bool {
            $drawn += $pages;

            return true;
        });

        self::assertSame(DocumentOutcome::LimitReached, $outcome);
        self::assertNotSame([], $drawn);
        self::assertLessThan(200, count($drawn));
    }

    public function testPagesAreHandedOverWhileTheRunDrawsTheNextOnes(): void
    {
        $path = $this->pages(40);
        $batches = [];

        $outcome = new PopplerDocument()->draw($path, 9, 28, 2400, $this->folder . '/pages', static function (array $pages) use (&$batches): bool {
            foreach ($pages as $file) {
                self::assertSame(2400, ((array) getimagesize($file))[0]);
                unlink($file);
            }
            $batches[] = array_keys($pages);

            return true;
        });

        self::assertSame(DocumentOutcome::Done, $outcome);
        self::assertSame(range(9, 28), array_merge(...$batches));
        self::assertGreaterThan(1, array_filter($batches) |> count(...));
    }

    public function testTheCallerStopsARun(): void
    {
        $path = $this->pages(200);
        $started = hrtime(true);

        self::assertNull(new PopplerDocument()->draw($path, 1, 200, 2400, $this->folder . '/pages', static fn(array $pages): bool => $pages === []));
        self::assertLessThan(3_000_000_000, hrtime(true) - $started);
    }

    public function testALinkInPlaceOfTheDocumentIsNotFollowed(): void
    {
        $path = $this->pdf(SamplePdf::document(self::TEXTS));
        symlink($path, $this->folder . '/link.pdf');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not a canonical regular file');
        new PopplerDocument()->pages($this->folder . '/link.pdf');
    }

    public function testAProgramGetsNoVariableOfTheWorker(): void
    {
        $path = $this->pages(40);
        putenv('BAANDER_TEST_CREDENTIAL=winter');
        $environment = null;
        try {
            new PopplerDocument()->draw($path, 1, 40, 2400, $this->folder . '/pages', static function (array $pages) use (&$environment): bool {
                $environment = self::environmentOfTheProgram();

                return $pages === [];
            });
        } finally {
            putenv('BAANDER_TEST_CREDENTIAL');
        }

        self::assertSame("PATH=/usr/bin:/bin\0LANG=C\0LC_ALL=C\0OMP_THREAD_LIMIT=1\0", $environment);
    }

    /** @return array<int, list<array{text: string, box: array{int, int, int, int}, line: int, block: int}>> by page */
    private function words(string $path, int $first, int $last): array
    {
        $pages = [];
        $outcome = new PopplerDocument()->words($path, $first, $last, $this->folder . '/pages', static fn (): bool => true, static function (int $page, array $words) use (&$pages): void {
            $pages[$page] = $words;
        });
        self::assertSame(DocumentOutcome::Done, $outcome);

        return $pages;
    }

    /**
     * Where a color stands on a picture.
     *
     * @param array{float, float, float} $color
     *
     * @return array{int, int, int, int} left, top, right and bottom in ten-thousandths of the picture
     */
    private static function inkOf(GdImage $picture, array $color): array
    {
        [$width, $height] = [imagesx($picture), imagesy($picture)];
        $edges = [$width, $height, 0, 0];
        // Every second pixel is enough beside the tolerance of the comparison.
        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                $pixel = imagecolorat($picture, $x, $y);
                $distance = abs(($pixel >> 16 & 255) - 255 * $color[0]) + abs(($pixel >> 8 & 255) - 255 * $color[1]) + abs(($pixel & 255) - 255 * $color[2]);
                if ($distance < 40) {
                    $edges = [min($edges[0], $x), min($edges[1], $y), max($edges[2], $x), max($edges[3], $y)];
                }
            }
        }
        self::assertGreaterThan($edges[0], $edges[2], 'The color is on the picture.');

        return [
            (int) round($edges[0] / $width * 10_000),
            (int) round($edges[1] / $height * 10_000),
            (int) round($edges[2] / $width * 10_000),
            (int) round($edges[3] / $height * 10_000),
        ];
    }

    private static function environmentOfTheProgram(): ?string
    {
        foreach (glob('/proc/self/task/*/children') ?: [] as $children) {
            foreach (explode(' ', trim((string) file_get_contents($children))) as $process) {
                if (@file_get_contents('/proc/' . $process . '/comm') === "pdftoppm\n") {
                    return (string) file_get_contents('/proc/' . $process . '/environ');
                }
            }
        }

        return null;
    }

    private function pages(int $count): string
    {
        $texts = array_fill(0, $count, 'alpha');

        return $this->pdf(SamplePdf::document($texts));
    }

    private function pdf(string $document): string
    {
        $path = $this->folder . '/' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($path, $document);

        return $path;
    }
}
