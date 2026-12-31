<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Pdf;

use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentPages;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Document\PdfPageWords;
use App\Transcode\Application\Port\Document\PdfText;
use App\Transcode\Infrastructure\Document\ConfinedProgram;
use RuntimeException;

/** Runs Poppler's pdfinfo, pdftotext and pdftoppm, and Tesseract, under the disc runtime's `confine` mode. */
final readonly class PopplerDocument implements PdfDocumentPortInterface
{
    /** In one run, a manual of 383 pages took 24.6 of the 30 seconds. */
    private const int TEXT_PAGES_PER_RUN = 100;

    /** The caller holds the text of the whole document in memory and stores it; this is more than a million words. */
    private const int TEXT_BYTES = 8 * 1024 ** 2;

    /** One import waits for all runs of a document, and 100 of them at the time limit would take 50 minutes. */
    private const int TEXT_SECONDS = 300;

    /** Each page costs a stored size and a hundredth of a run for its text. */
    private const int MAX_PAGES = 10_000;

    /** The digits of MAX_PAGES, to which pdftoppm pads a page number at most. */
    private const int PAGE_DIGITS = 5;

    /** GD decodes a cover in the caller's heap at four bytes a pixel: 40 MB. */
    private const int COVER_PIXELS = 10_000_000;

    /** A page picture is held to the bound that the image converter sets for any picture: 200 MB in the program that shows it. */
    private const int PICTURE_PIXELS = 50_000_000;

    /** Tesseract finds 2 percent more words at 300 dots per inch, and takes a fifth longer. */
    private const int RECOGNITION_DPI = 200;

    /** A byte each in a grey picture, whose file the launcher limits to 16 MiB. A larger page is drawn smaller. */
    private const int RECOGNITION_PIXELS = 15_000_000;

    /** The slowest of 60 magazine pages took 18 seconds beside eleven others. */
    private const int RECOGNITION_SECONDS = 120;

    private const string SCRATCH = 'baander-pdf-';

    private const string LANGUAGES = 'dan+eng+deu+nor+swe';

    /**
     * The launcher's memory limit ends a program with an uncaught exception, or leaves it running
     * without the page or image it had no memory for, and then its exit code is 0.
     */
    private const string MEMORY_FAILURE = '/^(?:Out of memory|terminate called after throwing an instance of \'std::(?:bad_alloc|bad_array_new_length|length_error)\')/m';

    public function __construct(private int $timeoutSeconds = 30, private int $textSeconds = self::TEXT_SECONDS)
    {
    }

    public function pages(string $path): DocumentPages
    {
        return ConfinedProgram::inScratch(self::SCRATCH, function (string $scratch) use ($path): DocumentPages {
            $result = $this->run($path, $scratch, ['pdfinfo', '-f', '1', '-l', '-1', $path]);
            $outcome = self::outcome($result);
            if ($outcome !== DocumentOutcome::Done) {
                return new DocumentPages($outcome);
            }
            $sizes = self::sizes($result['output']);

            return match (true) {
                $sizes === [] => new DocumentPages(DocumentOutcome::Damaged),
                count($sizes) > self::MAX_PAGES => new DocumentPages(DocumentOutcome::LimitReached),
                default => new DocumentPages($outcome, $sizes),
            };
        });
    }

    public function text(string $path, int $pageCount): PdfText
    {
        $pages = [];
        $bytes = 0;
        $stopAt = hrtime(true) + $this->textSeconds * 1_000_000_000;
        for ($first = 1; $first <= $pageCount; $first += self::TEXT_PAGES_PER_RUN) {
            $last = min($pageCount, $first + self::TEXT_PAGES_PER_RUN - 1);
            $part = $this->textOf($path, $first, $last);
            if ($part->outcome !== DocumentOutcome::Done) {
                return $part;
            }
            $bytes += array_map(strlen(...), $part->pages) |> array_sum(...);
            if ($bytes > self::TEXT_BYTES || ($last < $pageCount && hrtime(true) > $stopAt)) {
                return new PdfText(DocumentOutcome::LimitReached);
            }
            array_push($pages, ...$part->pages);
        }

        return new PdfText(DocumentOutcome::Done, $pages);
    }

    private function textOf(string $path, int $first, int $last): PdfText
    {
        return ConfinedProgram::inScratch(self::SCRATCH, function (string $scratch) use ($path, $first, $last): PdfText {
            $file = $scratch . '/text';
            $outcome = self::outcome($this->run($path, $scratch, [
                'pdftotext', '-enc', 'UTF-8', '-eol', 'unix', '-f', (string) $first, '-l', (string) $last, $path, $file,
            ]));
            if ($outcome !== DocumentOutcome::Done) {
                return new PdfText($outcome);
            }
            $text = (string) file_get_contents($file);
            // pdftotext ignores a failed write, and ends every page with a form feed.
            if (!str_ends_with($text, "\f")) {
                throw new RuntimeException('The text of a PDF did not fit in the scratch folder.');
            }
            // A font can map a glyph to a form feed; the one that ends a page stands at the start of a line.
            $pages = preg_split('/(?<![^\n\f])\f/', $text) ?: [];
            array_pop($pages);

            return new PdfText($outcome, array_map(self::readable(...), $pages));
        });
    }

    public function cover(string $path, int $width): DocumentCover
    {
        return ConfinedProgram::inScratch(self::SCRATCH, function (string $scratch) use ($path, $width): DocumentCover {
            $outcome = self::outcome($this->run($path, $scratch, self::drawing($path, 1, 1, $width, $scratch)));
            if ($outcome !== DocumentOutcome::Done) {
                return new DocumentCover($outcome);
            }
            $file = self::pictures($scratch, [1])[1] ?? null;

            return $file !== null && self::isDrawn($file, $width, self::COVER_PIXELS)
                ? new DocumentCover($outcome, (string) file_get_contents($file))
                : new DocumentCover(DocumentOutcome::LimitReached);
        });
    }

    public function draw(string $path, int $first, int $last, int $width, string $directory, callable $follow): ?DocumentOutcome
    {
        $unfinished = range($first, $last);
        $undrawn = false;
        $stopped = false;
        $report = static function () use ($width, $directory, $follow, &$unfinished, &$undrawn, &$stopped): bool {
            $new = self::pictures($directory, $unfinished);
            $unfinished = array_diff($unfinished, array_keys($new));
            $drawn = array_filter($new, static fn(string $file): bool => self::isDrawn($file, $width, self::PICTURE_PIXELS));
            $undrawn = $undrawn || count($drawn) < count($new);
            $stopped = !$follow($drawn);

            return !$stopped;
        };
        $result = $this->run($path, $directory, self::drawing($path, $first, $last, $width, $directory), $report);
        if ($stopped) {
            return null;
        }
        $report();
        $outcome = self::outcome($result);

        return $undrawn && $outcome === DocumentOutcome::Done ? DocumentOutcome::LimitReached : $outcome;
    }

    public function words(string $path, int $first, int $last, string $directory, callable $follow, callable $keep): ?DocumentOutcome
    {
        $stopped = false;
        $continue = static function () use ($follow, &$stopped): bool {
            $stopped = !$follow();

            return !$stopped;
        };
        $range = ['-f', (string) $first, '-l', (string) $last];
        $file = $directory . '/words';
        $reports = [];
        foreach ([
            ['pdfinfo', ...$range, $path],
            ['pdftotext', '-bbox-layout', '-cropbox', '-enc', 'UTF-8', '-eol', 'unix', ...$range, $path, $file],
        ] as $command) {
            $result = $this->run($path, $directory, $command, $continue);
            if ($stopped) {
                return null;
            }
            $outcome = self::outcome($result);
            if ($outcome !== DocumentOutcome::Done) {
                return $outcome;
            }
            $reports[] = $result['output'];
        }

        return PlacedWords::each($file, $first, $last, self::sizes($reports[0]), $keep) ? DocumentOutcome::Done : DocumentOutcome::Damaged;
    }

    public function recognize(string $path, int $page): PdfPageWords
    {
        return ConfinedProgram::inScratch(self::SCRATCH, function (string $scratch) use ($path, $page): PdfPageWords {
            $range = ['-f', (string) $page, '-l', (string) $page];
            $info = $this->run($path, $scratch, ['pdfinfo', ...$range, $path]);
            $outcome = self::outcome($info);
            $size = self::sizes($info['output'])[0] ?? null;
            if ($outcome !== DocumentOutcome::Done || $size === null) {
                return new PdfPageWords($outcome === DocumentOutcome::Done ? DocumentOutcome::Damaged : $outcome);
            }
            $dpi = self::recognitionDpi($size);
            $picture = $scratch . '/page.pgm';
            $outcome = self::outcome($this->run($path, $scratch, [
                'pdftoppm', ...self::asSeen((int) round($size->width / 72 * $dpi)), '-gray', '-singlefile', ...$range, $path, $scratch . '/page',
            ]));
            if ($outcome !== DocumentOutcome::Done) {
                return new PdfPageWords($outcome);
            }
            [$width, $height] = self::greySize($picture);
            $outcome = self::outcome($this->run($picture, $scratch, [
                'tesseract', $picture, $scratch . '/words', '-l', self::LANGUAGES, '--dpi', (string) (int) round($dpi), '--psm', '3', 'tsv',
            ], seconds: self::RECOGNITION_SECONDS));

            return match ($outcome) {
                DocumentOutcome::Done => new PdfPageWords($outcome, RecognizedWords::read($scratch . '/words.tsv', $width, $height)),
                // The server drew the picture, so what fails here says nothing about the page.
                DocumentOutcome::Damaged => new PdfPageWords(DocumentOutcome::LimitReached),
                default => new PdfPageWords($outcome),
            };
        });
    }

    private static function recognitionDpi(PageSize $size): float
    {
        // A document can state sides whose product is zero.
        $pixels = max(1.0, $size->width * $size->height * (self::RECOGNITION_DPI / 72) ** 2);

        return self::RECOGNITION_DPI * min(1.0, sqrt(self::RECOGNITION_PIXELS / $pixels));
    }

    /**
     * The width and height that a grey picture of pdftoppm states in its first lines.
     *
     * @return array{int, int}
     */
    private static function greySize(string $picture): array
    {
        if (preg_match('/^P5\n(\d+) (\d+)\n255\n/', (string) @file_get_contents($picture, length: 32), $size) !== 1) {
            throw new RuntimeException('The picture of a page is missing.');
        }

        return [(int) $size[1], (int) $size[2]];
    }

    /**
     * @param non-empty-list<string> $command
     * @param null|callable(): bool $continue
     *
     * @return array{code: int, output: string, error: string}
     */
    private function run(string $path, string $scratch, array $command, ?callable $continue = null, ?int $seconds = null): array
    {
        return ConfinedProgram::run($path, $scratch, $command, $seconds ?? $this->timeoutSeconds, $continue);
    }

    /** @param array{code: int, output: string, error: string} $result */
    private static function outcome(array $result): DocumentOutcome
    {
        $error = $result['error'];

        return ConfinedProgram::outcome($result) ?? match (true) {
            preg_match(self::MEMORY_FAILURE, $error) === 1 => DocumentOutcome::LimitReached,
            $result['code'] === 0 => DocumentOutcome::Done,
            // The second form names a rights manager in place of a password.
            preg_match('/^(?:Command Line Error: Incorrect password|Syntax Error: .* security handler$)/m', $error) === 1 => DocumentOutcome::Encrypted,
            default => DocumentOutcome::Damaged,
        };
    }

    /**
     * The sizes that pdfinfo lists. The page count stands after every text of the document, so no title
     * can pass for a line of the list. A page that the document counts and does not hold measures 0 by 0
     * and stands last; no program can draw it.
     *
     * @return list<PageSize>
     */
    private static function sizes(string $report): array
    {
        $list = substr($report, (int) strrpos($report, "\nPages: "));
        preg_match_all('/^Page +\d+ size: +(\S+) x (\S+) pts.*\nPage +\d+ rot: +(\d+)$/m', $list, $pages, PREG_SET_ORDER);
        $sizes = [];
        foreach ($pages as [, $width, $height, $turn]) {
            if ((float) $width <= 0.0 || (float) $height <= 0.0) {
                break;
            }
            $sizes[] = (int) $turn % 180 === 0
                ? new PageSize((float) $width, (float) $height)
                : new PageSize((float) $height, (float) $width);
        }

        return $sizes;
    }

    private static function readable(string $page): string
    {
        return str_replace("\0", '', mb_scrub($page, 'UTF-8')) |> trim(...);
    }

    /** @return non-empty-list<string> */
    private static function drawing(string $path, int $first, int $last, int $width, string $directory): array
    {
        return [
            'pdftoppm', ...self::asSeen($width), '-jpeg', '-jpegopt', 'quality=80',
            '-f', (string) $first, '-l', (string) $last, $path, $directory . '/page',
        ];
    }

    /**
     * The crop box and the page's turn decide what a reader sees; without the two options pdftoppm draws
     * the printer's margin too and measures the width of a turned page along its height. Annotations stay
     * out because Poppler draws a box around each link of a page that names a border for it.
     *
     * @return non-empty-list<string>
     */
    private static function asSeen(int $width): array
    {
        return ['-hide-annotations', '-cropbox', '-scale-dimension-before-rotation', '-scale-to-x', (string) $width, '-scale-to-y', '-1'];
    }

    /**
     * The complete pictures of the pages. pdftoppm pads the page number to the length of the page count.
     * The folder is not listed, because the program decides how many files it holds.
     *
     * @param array<int> $pages
     *
     * @return array<int, string> files by page number
     */
    private static function pictures(string $directory, array $pages): array
    {
        $pictures = [];
        foreach ($pages as $page) {
            for ($digits = 1; $digits <= self::PAGE_DIGITS; ++$digits) {
                $file = sprintf('%s/page-%0*d.jpg', $directory, $digits, $page);
                if (is_file($file) && self::isComplete($file)) {
                    $pictures[$page] = $file;
                    break;
                }
            }
        }

        return $pictures;
    }

    /** The end marker, which a JPEG's data cannot contain, is the last thing that pdftoppm writes. */
    private static function isComplete(string $file): bool
    {
        $picture = fopen($file, 'rb');
        if ($picture === false) {
            return false;
        }
        fseek($picture, -2, SEEK_END);
        $end = fread($picture, 2);
        fclose($picture);

        return $end === "\xFF\xD9";
    }

    /** A page without memory for its bitmap becomes a picture of one pixel. */
    private static function isDrawn(string $file, int $width, int $pixels): bool
    {
        $size = @getimagesize($file);

        return $size !== false && $size[2] === IMAGETYPE_JPEG && $size[0] >= $width && $size[0] * $size[1] <= $pixels;
    }
}
