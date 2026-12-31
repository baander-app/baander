<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Tests\Fixtures\Comic\SampleComic;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Infrastructure\Comic\ComicArchive;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Runs the image's comic reader and FFmpeg under the image's launcher, as a queue worker and the media worker do. */
final class ComicArchiveTest extends TestCase
{
    private const string INFO = '<ComicInfo><Series>Sample Tales</Series></ComicInfo>';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/baander-archive-test-' . bin2hex(random_bytes(8));
        mkdir($this->folder . '/pages', 0700, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        self::assertSame([], glob(sys_get_temp_dir() . '/baander-comic-*'), 'No scratch folder outlives its call.');
    }

    /** @param Closure(string, array<string, string>): void $write */
    #[DataProvider('archives')]
    public function testAComicAnswersItsPagesWhatItSaysOfItselfItsCoverAndPictures(Closure $write): void
    {
        $path = $this->folder . '/Sample Tales 1.cbr';
        $write($path, [
            'Tales/10.jpg' => SampleComic::page('jpg', 400, 600, 0, 0, 200),
            'Tales/2.jpg' => SampleComic::page('jpg', 1200, 600, 0, 200, 0),
            'Tales/1.jpg' => SampleComic::page('jpg', 400, 600, 200, 0, 0),
            'ComicInfo.xml' => self::INFO,
        ]);
        $comics = new ComicArchive();

        $pages = $comics->read($path);
        $cover = $comics->cover($path, 1200);

        self::assertSame(DocumentOutcome::Done, $pages->outcome);
        self::assertEquals([new PageSize(400, 600), new PageSize(1200, 600), new PageSize(400, 600)], $pages->sizes);
        self::assertSame(self::INFO, $pages->info);
        self::assertSame([400, 600, IMAGETYPE_JPEG], array_slice((array) getimagesizefromstring($cover->jpeg), 0, 3), 'No picture is wider than its page.');
        [$outcome, $drawn] = $this->draw($path, [3, 1, 2], 240);
        self::assertSame([DocumentOutcome::Done, [3, 1, 2]], [$outcome, array_keys($drawn)], 'The pages come in the order in which a reader wants them.');
        self::assertSame([3 => [240, 360], 1 => [240, 360], 2 => [240, 120]], array_map(static fn(array $page): array => $page['size'], $drawn));
        self::assertSame([3 => 'blue', 1 => 'red', 2 => 'green'], array_map(static fn(array $page): string => self::colour($page['middle']), $drawn));
        self::assertSame([], glob($this->folder . '/pages/*'), 'What was unpacked is gone.');
    }

    /** @return iterable<string, array{Closure(string, array<string, string>): void}> */
    public static function archives(): iterable
    {
        yield 'ZIP' => [SampleComic::zip(...)];
        yield 'RAR 4' => [static function (string $path, array $files): void {
            file_put_contents($path, SampleComic::rar4($files));
        }];
        yield 'RAR 5' => [static function (string $path, array $files): void {
            file_put_contents($path, SampleComic::rar5($files));
        }];
    }

    public function testEveryFormatOfAPageIsMeasuredAndDrawnOnWhite(): void
    {
        $files = array_combine(['1.jpg', '2.png', '3.gif', '4.webp', '5.bmp'], array_map(
            static fn(string $format): string => SampleComic::page($format, 300, 450, 200, 0, 0),
            ['jpg', 'png', 'gif', 'webp', 'bmp'],
        ));
        // Neither of the last two is what its name says.
        $files += ['6.png' => SampleComic::transparentPage(300, 450), '7.avif' => $files['1.jpg'], '8.jpg' => $this->encoded('8.tiff', 'tiff'), '9.jxl' => $this->encoded('9.jxl', 'libjxl')];
        SampleComic::zip($path = $this->folder . '/a.cbz', $files);

        self::assertEquals(array_fill(0, 9, new PageSize(300, 450)), new ComicArchive()->read($path)->sizes);
        [$outcome, $drawn] = $this->draw($path, range(1, 9), 1600);

        self::assertSame(DocumentOutcome::Done, $outcome);
        self::assertSame(array_fill(1, 9, 'red'), array_map(static fn(array $page): string => self::colour($page['middle']), $drawn));
        self::assertSame('white', self::colour($drawn[6]['corner']), 'A transparent place shows the paper.');
    }

    public function testABrokenPageCostsOnlyItself(): void
    {
        $good = SampleComic::page('jpg', 300, 450, 200, 0, 0);
        SampleComic::zip($path = $this->folder . '/a.cbz', ['1.jpg' => $good, '2.jpg' => 'no picture', '3.jpg' => $good, '4.jpg' => '']);

        self::assertEquals([new PageSize(300, 450), new PageSize(0, 0), new PageSize(300, 450), new PageSize(0, 0)], new ComicArchive()->read($path)->sizes);
        [$outcome, $drawn] = $this->draw($path, [2, 3, 4, 1], 240);

        self::assertSame([DocumentOutcome::Damaged, [3, 1]], [$outcome, array_keys($drawn)]);
    }

    public function testADamagedEntryLeavesTheOthersReadable(): void
    {
        $files = array_combine(['1.jpg', '2.jpg', '3.jpg'], array_map(static fn(int $shade): string => SampleComic::page('jpg', 300, 450, 200, $shade, 0), [0, 20, 40]));
        $archive = SampleComic::rar5($files);
        $path = $this->folder . '/a.cbr';
        // Its checksum no longer fits, and the marker of a JPEG is gone.
        $damaged = substr_replace($archive, str_repeat('x', 100), (int) strpos($archive, $files['2.jpg']), 100);
        file_put_contents($path, $damaged);

        [$outcome, $drawn] = $this->draw($path, [1, 2, 3], 240);

        self::assertSame([DocumentOutcome::Damaged, [1, 3]], [$outcome, array_keys($drawn)]);
    }

    /** Here libarchive reports an error that it can end the whole archive with, unlike for a wrong checksum. */
    public function testAPageWhoseDataIsBrokenLeavesThoseBehindItReadable(): void
    {
        $files = [];
        foreach (range(1, 6) as $number) {
            $files[$number . '.png'] = SampleComic::transparentPage(300, 400 + 10 * $number);
        }
        SampleComic::zip($path = $this->folder . '/a.cbz', $files);
        $archive = (string) file_get_contents($path);
        $third = (int) strpos($archive, "3.png") + strlen('3.png');
        file_put_contents($path, substr_replace($archive, "\xFF\xFF\xFF\xFF", $third, 4));

        $heights = array_map(static fn(PageSize $size): float => $size->height, new ComicArchive()->read($path)->sizes);
        [$outcome, $drawn] = $this->draw($path, [3, 4, 5, 6, 1, 2], 240);

        self::assertSame([410.0, 420.0, 0.0, 440.0, 450.0, 460.0], $heights);
        self::assertSame([DocumentOutcome::Damaged, [4, 5, 6, 1, 2]], [$outcome, array_keys($drawn)]);
    }

    /** Twenty-four of these pages take 360 MB, more than the scratch folder of a run may hold. */
    public function testPagesThatTogetherDoNotFitTheScratchFolderAreUnpackedInParts(): void
    {
        $page = SampleComic::page('bmp', 2000, 2500, 200, 0, 0);
        $names = array_map(static fn(int $number): string => $number . '.bmp', range(1, 24));
        SampleComic::zip($path = $this->folder . '/a.cbz', array_fill_keys($names, $page));
        unset($page);

        [$outcome, $drawn] = $this->draw($path, range(1, 24), 240);

        self::assertSame([DocumentOutcome::Done, range(1, 24)], [$outcome, array_keys($drawn)]);
        self::assertSame([240, 300], $drawn[24]['size']);
    }

    public function testAListOfNamesWithoutEndIsNotRead(): void
    {
        $names = array_map(static fn(int $number): string => str_pad((string) $number, 1_020, 'n') . '.jpg', range(1, 13_000));
        SampleComic::zip($path = $this->folder . '/a.cbz', array_fill_keys($names, ''));
        unset($names);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertSame(DocumentOutcome::LimitReached, new ComicArchive()->read($path)->outcome);
        self::assertLessThan(10 * 1024 ** 2, memory_get_peak_usage() - $before);
    }

    public function testAnEntryThatExpandsWithoutEndIsCutAndNotDrawn(): void
    {
        $archive = new \ZipArchive();
        $archive->open($path = $this->folder . '/a.cbz', \ZipArchive::CREATE);
        file_put_contents($this->folder . '/zeros', '');
        $zeros = fopen($this->folder . '/zeros', 'r+b');
        ftruncate($zeros, 400 * 1024 ** 2);
        fclose($zeros);
        $archive->addFile($this->folder . '/zeros', '1.jpg');
        $archive->addFromString('2.jpg', SampleComic::page('jpg', 300, 450, 200, 0, 0));
        $archive->close();
        unlink($this->folder . '/zeros');

        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertEquals([new PageSize(0, 0), new PageSize(300, 450)], new ComicArchive()->read($path)->sizes);
        [$outcome, $drawn] = $this->draw($path, [1, 2], 240);

        self::assertSame([DocumentOutcome::LimitReached, [2]], [$outcome, array_keys($drawn)]);
        self::assertLessThan(16 * 1024 ** 2, memory_get_peak_usage() - $before, 'A file that is no picture is not read into memory.');
    }

    /** A JPEG that ends too early is drawn as far as it goes, so the cut has to be noticed before. */
    public function testAPageOverTheLimitIsNotDrawnFromItsFirstPart(): void
    {
        $page = SampleComic::page('jpg', 300, 450, 200, 0, 0);
        SampleComic::zip($path = $this->folder . '/a.cbz', ['1.jpg' => $page, '2.jpg' => $page . str_repeat("\0", 65 * 1024 ** 2), '3.jpg' => $page]);

        [$outcome, $drawn] = $this->draw($path, [1, 2, 3], 240);

        self::assertSame([DocumentOutcome::LimitReached, [1, 3]], [$outcome, array_keys($drawn)]);
    }

    public function testTheTimeForAllPagesEndsTheWork(): void
    {
        SampleComic::zip($path = $this->folder . '/a.cbz', ['1.jpg' => SampleComic::page('jpg', 300, 450, 200, 0, 0), '2.jpg' => SampleComic::page('jpg', 300, 450, 0, 200, 0)]);

        [$outcome, $drawn] = $this->draw($path, [1, 2], 240, new ComicArchive(batchSeconds: 0));
        $pages = new ComicArchive(readSeconds: 0)->read($path);

        self::assertSame([DocumentOutcome::LimitReached, []], [$outcome, $drawn]);
        self::assertEquals([DocumentOutcome::Done, [new PageSize(0, 0), new PageSize(0, 0)]], [$pages->outcome, $pages->sizes], 'A comic that takes too long to measure still opens.');
    }

    /** The import decodes the cover in its own memory, and FFmpeg's encoder has the memory of the launcher. */
    public function testATallStripIsDrawnSmallerAndItsCoverSmallerStill(): void
    {
        SampleComic::zip($path = $this->folder . '/a.cbz', ['1.jpg' => $this->encoded('strip.jpg', 'mjpeg', '1600x28000')]);

        $cover = (array) getimagesizefromstring(new ComicArchive()->cover($path, 1200)->jpeg);
        [$outcome, $drawn] = $this->draw($path, [1], 1600);

        self::assertLessThanOrEqual(8_000_000, $cover[0] * $cover[1]);
        self::assertGreaterThan(7_900_000, $cover[0] * $cover[1]);
        self::assertSame(DocumentOutcome::Done, $outcome);
        self::assertSame([1216, 21282], $drawn[1]['size']);
    }

    /** White paper below the page takes twice the memory. */
    public function testATallStripWithTransparentPlacesIsDrawnSmaller(): void
    {
        SampleComic::zip($path = $this->folder . '/a.cbz', ['1.png' => $this->encoded('strip.png', 'png', '1600x28000', 'rgba'), '2.png' => $this->encoded('page.png', 'png', '2000x3000', 'rgba')]);

        [$outcome, $drawn] = $this->draw($path, [1, 2], 1600);

        self::assertSame(DocumentOutcome::Done, $outcome);
        self::assertSame([[782, 13684], [1600, 2400]], array_column($drawn, 'size'));
    }

    public function testAPhotoOfAPageStandsUpright(): void
    {
        $page = SampleComic::page('jpg', 450, 300, 200, 0, 0);
        SampleComic::zip($path = $this->folder . '/a.cbz', ['1.jpg' => $page, '3.jpg' => SampleComic::turned($page, 3), '6.jpg' => SampleComic::turned($page, 6), '8.jpg' => SampleComic::turned($page, 8)]);

        $sizes = new ComicArchive()->read($path)->sizes;
        [$outcome, $drawn] = $this->draw($path, [1, 2, 3, 4], 1600);

        self::assertEquals([new PageSize(450, 300), new PageSize(450, 300), new PageSize(300, 450), new PageSize(300, 450)], $sizes);
        self::assertSame(DocumentOutcome::Done, $outcome);
        self::assertSame([[450, 300], [450, 300], [300, 450], [300, 450]], array_column($drawn, 'size'));
    }

    public function testAnArchiveThatCannotBeReadSaysWhy(): void
    {
        $page = SampleComic::page('jpg', 300, 450, 200, 0, 0);
        SampleComic::zip($this->folder . '/secret.cbz', ['1.jpg' => $page], 'winter');
        SampleComic::zip($this->folder . '/empty.cbz', ['readme.txt' => 'No page here.']);
        file_put_contents($this->folder . '/noise.cbr', "Rar!\x1A\x07\x00" . str_repeat('noise', 500));
        $comics = new ComicArchive();
        $outcomes = array_map(
            fn(string $name): array => [$comics->read($this->folder . '/' . $name)->outcome, $comics->cover($this->folder . '/' . $name, 1200)->outcome],
            ['secret.cbz', 'empty.cbz', 'noise.cbr'],
        );

        self::assertSame([
            [DocumentOutcome::Encrypted, DocumentOutcome::Encrypted],
            [DocumentOutcome::Damaged, DocumentOutcome::Damaged],
            [DocumentOutcome::Damaged, DocumentOutcome::Damaged],
        ], $outcomes);
    }

    /** The media job asks for its claim once a second and answers true in between. */
    public function testAnAnswerFalseIsNotForgotten(): void
    {
        SampleComic::zip($path = $this->folder . '/a.cbz', array_fill_keys(['1.jpg', '2.jpg', '3.jpg'], SampleComic::page('jpg', 1500, 2000, 200, 0, 0)));
        $asked = 0;
        $drawn = [];

        $outcome = new ComicArchive()->draw($path, [1, 2, 3], 240, $this->folder . '/pages', static function (array $pages) use (&$asked, &$drawn): bool {
            array_push($drawn, ...array_keys($pages));

            return ++$asked !== 3;
        });

        self::assertSame([null, 3], [$outcome, $asked]);
        self::assertLessThan(3, count($drawn));
    }

    public function testAReaderWhoLeavesStopsTheWork(): void
    {
        SampleComic::zip($path = $this->folder . '/a.cbz', array_fill_keys(['1.jpg', '2.jpg'], SampleComic::page('jpg', 300, 450, 200, 0, 0)));
        $drawn = [];

        $outcome = new ComicArchive()->draw($path, [1, 2], 240, $this->folder . '/pages', static function (array $pages) use (&$drawn): bool {
            array_push($drawn, ...array_keys($pages));

            return $drawn === [];
        });

        self::assertSame([null, [1]], [$outcome, $drawn]);
    }

    /**
     * @param non-empty-list<int> $pages
     *
     * @return array{?DocumentOutcome, array<int, array{size: array{int, int}, middle: int, corner: int}>}
     */
    private function draw(string $path, array $pages, int $width, ComicArchive $comics = new ComicArchive()): array
    {
        $drawn = [];
        $outcome = $comics->draw($path, $pages, $width, $this->folder . '/pages', static function (array $new) use (&$drawn): bool {
            foreach ($new as $page => $file) {
                $picture = imagecreatefromjpeg($file);
                [$across, $down] = [imagesx($picture), imagesy($picture)];
                $drawn[$page] = [
                    'size' => [$across, $down],
                    'middle' => (int) imagecolorat($picture, intdiv($across, 2), intdiv($down, 2)),
                    'corner' => (int) imagecolorat($picture, 2, 2),
                ];
                unlink($file);
            }

            return true;
        });

        return [$outcome, $drawn];
    }

    private static function colour(int $colour): string
    {
        [$red, $green, $blue] = [$colour >> 16 & 0xFF, $colour >> 8 & 0xFF, $colour & 0xFF];

        return match (true) {
            min($red, $green, $blue) > 240 => 'white',
            $red > 150 && max($green, $blue) < 60 => 'red',
            $green > 150 && max($red, $blue) < 60 => 'green',
            $blue > 150 && max($red, $green) < 60 => 'blue',
            default => sprintf('%06x', $colour),
        };
    }

    /** A red page in a format that PHP does not write. */
    private function encoded(string $name, string $codec, string $size = '300x450', ?string $pixels = null): string
    {
        $file = $this->folder . '/' . $name;
        exec('ffmpeg -v error -f lavfi -i color=0xC80000:s=' . $size . ' -frames:v 1 -c:v ' . $codec . ($pixels === null ? '' : ' -pix_fmt ' . $pixels) . ' -f image2 -update 1 ' . escapeshellarg($file) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        return (string) file_get_contents($file);
    }
}
