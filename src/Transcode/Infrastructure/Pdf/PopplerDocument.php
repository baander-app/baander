<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Pdf;

use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Transcode\Application\Port\Pdf\PdfCover;
use App\Transcode\Application\Port\Pdf\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use App\Transcode\Application\Port\Pdf\PdfPages;
use App\Transcode\Application\Port\Pdf\PdfPageSize;
use App\Transcode\Application\Port\Pdf\PdfText;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/** Runs Poppler's pdfinfo, pdftotext and pdftoppm under the disc runtime's `confine` mode. */
final readonly class PopplerDocument implements PdfDocumentPortInterface
{
    /** In one run, a manual of 383 pages took 24.6 of the 30 seconds. */
    private const int TEXT_PAGES_PER_RUN = 100;

    private const int KILLED = 128 + SIGKILL;

    /**
     * How a run past a limit ends: too much output on the local path, a file over the launcher's size
     * limit, or a kill for the time, the output on the native daemon's path or the host's memory.
     */
    private const array LIMIT_EXITS = [-1, 128 + SIGXFSZ, self::KILLED];

    /**
     * The launcher's memory limit ends a program with an uncaught exception, or leaves it running
     * without the page or image it had no memory for, and then its exit code is 0.
     */
    private const string MEMORY_FAILURE = '/^(?:Out of memory|terminate called after throwing an instance of \'std::(?:bad_alloc|bad_array_new_length|length_error)\')/m';

    private const string LAUNCH_FAILURE = 'Confined media command failed: ';

    public function __construct(private int $timeoutSeconds = 30)
    {
    }

    public function pages(string $path): PdfPages
    {
        return self::inScratch(function (string $scratch) use ($path): PdfPages {
            $result = $this->run($path, $scratch, ['pdfinfo', '-f', '1', '-l', '-1', $path]);
            $outcome = self::outcome($result);
            if ($outcome !== PdfOutcome::Done) {
                return new PdfPages($outcome);
            }
            $sizes = self::sizes($result['output']);

            return $sizes === [] ? new PdfPages(PdfOutcome::Damaged) : new PdfPages($outcome, $sizes);
        });
    }

    public function text(string $path, int $pageCount): PdfText
    {
        $pages = [];
        for ($first = 1; $first <= $pageCount; $first += self::TEXT_PAGES_PER_RUN) {
            $last = min($pageCount, $first + self::TEXT_PAGES_PER_RUN - 1);
            $part = $this->textOf($path, $first, $last);
            if ($part->outcome !== PdfOutcome::Done) {
                return $part;
            }
            array_push($pages, ...$part->pages);
        }

        return new PdfText(PdfOutcome::Done, $pages);
    }

    private function textOf(string $path, int $first, int $last): PdfText
    {
        return self::inScratch(function (string $scratch) use ($path, $first, $last): PdfText {
            $file = $scratch . '/text';
            $outcome = self::outcome($this->run($path, $scratch, [
                'pdftotext', '-enc', 'UTF-8', '-eol', 'unix', '-f', (string) $first, '-l', (string) $last, $path, $file,
            ]));
            if ($outcome !== PdfOutcome::Done) {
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

    public function cover(string $path, int $width): PdfCover
    {
        return self::inScratch(function (string $scratch) use ($path, $width): PdfCover {
            $outcome = self::outcome($this->run($path, $scratch, self::drawing($path, 1, 1, $width, $scratch)));
            if ($outcome !== PdfOutcome::Done) {
                return new PdfCover($outcome);
            }
            $file = self::pictures($scratch, 1, 1)[1] ?? null;

            return $file !== null && self::isDrawn($file, $width)
                ? new PdfCover($outcome, (string) file_get_contents($file))
                : new PdfCover(PdfOutcome::LimitReached);
        });
    }

    public function draw(string $path, int $first, int $last, int $width, string $directory, callable $follow): ?PdfOutcome
    {
        $finished = [];
        $undrawn = false;
        $stopped = false;
        $report = static function () use ($first, $last, $width, $directory, $follow, &$finished, &$undrawn, &$stopped): bool {
            $new = array_diff_key(self::pictures($directory, $first, $last), $finished);
            $finished += $new;
            $drawn = array_filter($new, static fn(string $file): bool => self::isDrawn($file, $width));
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

        return $undrawn && $outcome === PdfOutcome::Done ? PdfOutcome::LimitReached : $outcome;
    }

    /**
     * @param non-empty-list<string> $command
     * @param null|callable(): bool $continue
     *
     * @return array{code: int, output: string, error: string}
     */
    private function run(string $path, string $scratch, array $command, ?callable $continue = null): array
    {
        try {
            return ProcessExecutor::exec(
                [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', $path, '--write', $scratch, '--', ...$command],
                $this->timeoutSeconds,
                $continue,
            );
        } catch (LocalProcessTimeoutException $timeout) {
            return ['code' => self::KILLED, 'output' => '', 'error' => $timeout->getMessage()];
        }
    }

    /** @param array{code: int, output: string, error: string} $result */
    private static function outcome(array $result): PdfOutcome
    {
        $error = $result['error'];

        return match (true) {
            preg_match('/^' . self::LAUNCH_FAILURE . '.*(?:Landlock|syscall filter)/', $error) === 1 => PdfOutcome::ConfinementUnavailable,
            str_starts_with($error, self::LAUNCH_FAILURE),
            str_contains($error, 'Output file write error') => throw new RuntimeException('A PDF program could not run: ' . trim($error)),
            in_array($result['code'], self::LIMIT_EXITS, true), preg_match(self::MEMORY_FAILURE, $error) === 1 => PdfOutcome::LimitReached,
            $result['code'] === 0 => PdfOutcome::Done,
            // The second form names a rights manager in place of a password.
            preg_match('/^(?:Command Line Error: Incorrect password|Syntax Error: .* security handler$)/m', $error) === 1 => PdfOutcome::Encrypted,
            default => PdfOutcome::Damaged,
        };
    }

    /**
     * The sizes that pdfinfo lists. The page count stands after every text of the document, so no title
     * can pass for a line of the list. A page that the document counts and does not hold measures 0 by 0
     * and stands last; no program can draw it.
     *
     * @return list<PdfPageSize>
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
                ? new PdfPageSize((float) $width, (float) $height)
                : new PdfPageSize((float) $height, (float) $width);
        }

        return $sizes;
    }

    private static function readable(string $page): string
    {
        return str_replace("\0", '', mb_scrub($page, 'UTF-8')) |> trim(...);
    }

    /**
     * The crop box and the page's turn decide what a reader sees; without the two options pdftoppm draws
     * the printer's margin too and measures the width of a turned page along its height.
     *
     * @return non-empty-list<string>
     */
    private static function drawing(string $path, int $first, int $last, int $width, string $directory): array
    {
        return [
            'pdftoppm', '-cropbox', '-scale-dimension-before-rotation', '-scale-to-x', (string) $width, '-scale-to-y', '-1',
            '-jpeg', '-jpegopt', 'quality=80', '-f', (string) $first, '-l', (string) $last, $path, $directory . '/page',
        ];
    }

    /**
     * The complete pictures in the folder. pdftoppm pads the page number to the length of the page count.
     *
     * @return array<int, string> files by page number
     */
    private static function pictures(string $directory, int $first, int $last): array
    {
        $pictures = [];
        foreach (scandir($directory) ?: [] as $name) {
            $page = preg_match('/^page-(\d+)\.jpg$/D', $name, $match) === 1 ? (int) $match[1] : 0;
            if ($page >= $first && $page <= $last && self::isComplete($directory . '/' . $name)) {
                $pictures[$page] = $directory . '/' . $name;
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
    private static function isDrawn(string $file, int $width): bool
    {
        $size = @getimagesize($file);

        return $size !== false && $size[0] >= $width;
    }

    /**
     * @template T
     *
     * @param callable(string): T $work
     *
     * @return T
     */
    private static function inScratch(callable $work): mixed
    {
        $scratch = sys_get_temp_dir() . '/baander-pdf-' . bin2hex(random_bytes(8));
        if (!mkdir($scratch, 0700)) {
            throw new RuntimeException('The scratch folder of a PDF program could not be created.');
        }
        try {
            return $work($scratch);
        } finally {
            new Filesystem()->remove($scratch);
        }
    }
}
