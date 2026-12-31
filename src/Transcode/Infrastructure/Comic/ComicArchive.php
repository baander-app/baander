<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Comic;

use App\Transcode\Application\Port\Document\ComicArchivePortInterface;
use App\Transcode\Application\Port\Document\ComicPages;
use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Infrastructure\Document\ArchiveProgram;
use App\Transcode\Infrastructure\Document\ConfinedProgram;

/**
 * Runs the comic reader of the disc runtime, and FFmpeg on what it unpacks, under the disc runtime's `confine`
 * mode. The pages are unpacked in parts that fit into the scratch folder; an archive that is compressed as a
 * whole is read from its start for each.
 */
final readonly class ComicArchive implements ComicArchivePortInterface
{
    private const string SCRATCH = 'baander-comic-';

    /** Enough for the size of nearly every picture; one behind a large colour profile is read whole. */
    private const int HEAD_BYTES = 128 * 1024;

    /** The launcher's limit for a file of the comic reader. A page that reaches it is cut there, and not drawn. */
    private const int PAGE_BYTES = 64 * 1024 ** 2;

    /** What the reader unpacks at a time, which leaves a quarter of the scratch folder to the drawn pages. */
    private const int PART_BYTES = ConfinedProgram::SCRATCH_BYTES / 4 * 3;

    private const int INFO_BYTES = 1024 ** 2;

    /** The caller stores a size for each. */
    private const int MAX_PAGES = 10_000;

    /**
     * @param int $unpackSeconds for one part
     * @param int $drawSeconds   for one page
     * @param int $batchSeconds  for all pages of one call of draw(): it holds the only slot that draws pages
     * @param int $readSeconds   after which the pages that are not measured yet stay so
     */
    public function __construct(
        private int $unpackSeconds = 120,
        private int $drawSeconds = 30,
        private int $batchSeconds = 150,
        private int $readSeconds = 300,
    ) {
    }

    #[\Override]
    public function read(string $path): ComicPages
    {
        return ConfinedProgram::inScratch(self::SCRATCH, function (string $scratch) use ($path): ComicPages {
            $deadline = self::in($this->readSeconds);
            [$outcome, $entries] = $this->entries($path, $scratch);
            if ($outcome !== DocumentOutcome::Done) {
                return new ComicPages($outcome);
            }
            if ($entries->pages === [] || count($entries->pages) > self::MAX_PAGES) {
                return new ComicPages($entries->pages === [] ? DocumentOutcome::Damaged : DocumentOutcome::LimitReached);
            }
            $sizes = array_fill(0, count($entries->pages), new PageSize(0.0, 0.0));
            $unmeasured = $entries->pages;
            foreach ([self::HEAD_BYTES, self::PAGE_BYTES] as $bytes) {
                $wanted = $unmeasured;
                $unmeasured = [];
                $outcome = $this->unpack($path, $scratch, $wanted, $bytes, function (int $page, string $file) use ($scratch, $bytes, $wanted, &$sizes, &$unmeasured): void {
                    $format = PageFormat::of($file);
                    if ($format === null) {
                        return;
                    }
                    $size = ($bytes === self::PAGE_BYTES ? PageDrawing::measure($file, $format, $scratch, $this->drawSeconds) : PageImage::of($file, $format))?->size;
                    $sizes[$page] = $size ?? $sizes[$page];
                    if ($size === null) {
                        $unmeasured[$page] = $wanted[$page];
                    }
                }, $deadline);
                if ($outcome === DocumentOutcome::Encrypted || $outcome === DocumentOutcome::ConfinementUnavailable) {
                    return new ComicPages($outcome);
                }
            }

            return new ComicPages(DocumentOutcome::Done, $sizes, $this->info($path, $scratch, $entries->info));
        });
    }

    #[\Override]
    public function cover(string $path, int $width): DocumentCover
    {
        return ConfinedProgram::inScratch(self::SCRATCH, function (string $scratch) use ($path, $width): DocumentCover {
            $jpeg = '';
            $outcome = $this->drawAll($path, [1], $width, PageDrawing::COVER_PIXELS, $scratch, static function (array $drawn) use (&$jpeg): bool {
                foreach ($drawn as $file) {
                    $jpeg = (string) file_get_contents($file);
                }

                return true;
            });

            return new DocumentCover($outcome ?? DocumentOutcome::LimitReached, $jpeg);
        });
    }

    #[\Override]
    public function draw(string $path, array $pages, int $width, string $directory, callable $follow): ?DocumentOutcome
    {
        return $this->drawAll($path, $pages, $width, PHP_INT_MAX, $directory, $follow);
    }

    /**
     * @param non-empty-list<int>                $pages
     * @param callable(array<int, string>): bool $follow
     */
    private function drawAll(string $path, array $pages, int $width, int $pixels, string $directory, callable $follow): ?DocumentOutcome
    {
        $deadline = self::in($this->batchSeconds);
        // The caller asks its owner only now and then, so an answer false must be kept.
        $goesOn = true;
        $report = static function (array $drawn = []) use ($follow, &$goesOn): bool {
            return $goesOn = $goesOn && $follow($drawn);
        };
        [$outcome, $entries] = $this->entries($path, $directory, $report(...));
        if ($outcome !== DocumentOutcome::Done) {
            return $outcome;
        }
        $wanted = [];
        foreach ($pages as $page) {
            $wanted[$page] = $entries->pages[$page - 1] ?? null;
        }
        $undrawn = $wanted;
        $unpacked = $this->unpack($path, $directory, array_filter($wanted), self::PAGE_BYTES, function (int $page, string $file) use ($width, $pixels, $directory, $report, $deadline, &$undrawn): bool {
            $picture = $directory . '/page-' . $page . '.jpg';
            if (!PageDrawing::draw($file, $picture, $width, $pixels, $directory, self::secondsUntil($deadline, $this->drawSeconds), $report(...))) {
                return $report();
            }
            unset($undrawn[$page]);

            return $report([$page => $picture]);
        }, $deadline, $report(...));

        return match (true) {
            $unpacked === null => null,
            $undrawn === [] => DocumentOutcome::Done,
            $unpacked === DocumentOutcome::Done => DocumentOutcome::Damaged,
            default => $unpacked,
        };
    }

    /**
     * @param null|callable(): bool $continue
     *
     * @return array{?DocumentOutcome, ComicEntries} null when `$continue` stopped the program
     */
    private function entries(string $path, string $scratch, ?callable $continue = null): array
    {
        $file = $scratch . '/entries';
        $outcome = ArchiveProgram::list($path, $scratch, $file, $this->unpackSeconds, $continue);
        $entries = ComicEntries::read($outcome === DocumentOutcome::Done ? (string) file_get_contents($file) : '');
        @unlink($file);

        return [$outcome, $entries];
    }

    /**
     * Unpacks the entries, or their first bytes, in parts and gives each file to `$use`, whose answer false ends the
     * work. An entry that the archive does not give is left out.
     *
     * @param array<int, ComicEntry>                   $entries  by any key, in the order in which they are wanted
     * @param callable(int, string): (bool|null|void)  $use      gets the key and the file, which is removed afterwards
     * @param null|callable(): bool                    $continue
     *
     * @return DocumentOutcome|null null when the caller stopped the work; else how the worst part ended
     */
    private function unpack(string $path, string $scratch, array $entries, int $bytes, callable $use, int $deadline, ?callable $continue = null): ?DocumentOutcome
    {
        $worst = DocumentOutcome::Done;
        foreach (self::parts($entries, $bytes) as $part) {
            $outcome = $this->unpackPart($path, $scratch, $part, $bytes, $deadline, $continue);
            if ($outcome === null || $outcome === DocumentOutcome::Encrypted || $outcome === DocumentOutcome::ConfinementUnavailable) {
                return $outcome;
            }
            $worst = $outcome === DocumentOutcome::Done ? $worst : $outcome;
            foreach ($part as $key => $entry) {
                $file = $scratch . '/' . $entry->number;
                if (is_file($file) && hrtime(true) >= $deadline) {
                    $worst = DocumentOutcome::LimitReached;
                    @unlink($file);
                }
                $goesOn = !is_file($file) || $use($key, $file) !== false;
                @unlink($file);
                if (!$goesOn) {
                    return null;
                }
            }
            if (hrtime(true) >= $deadline) {
                return DocumentOutcome::LimitReached;
            }
        }

        return $worst;
    }

    /**
     * Some archives end for libarchive at a damaged entry although the entries behind it are whole. The reader then
     * begins anew behind the last file that it gave.
     *
     * @param non-empty-array<int, ComicEntry> $part
     * @param null|callable(): bool            $continue
     */
    private function unpackPart(string $path, string $scratch, array $part, int $bytes, int $deadline, ?callable $continue): ?DocumentOutcome
    {
        $worst = DocumentOutcome::Done;
        $waiting = array_column($part, null, 'number');
        ksort($waiting);
        while ($waiting !== []) {
            $outcome = ArchiveProgram::extract($path, $scratch, $scratch, $bytes, array_keys($waiting), self::secondsUntil($deadline, $this->unpackSeconds), $continue);
            $given = array_filter($waiting, static fn(ComicEntry $entry): bool => is_file($scratch . '/' . $entry->number));
            $last = array_key_last($given);
            foreach ($given as $number => $entry) {
                $size = (int) filesize($scratch . '/' . $number);
                // A run that was ended leaves its last file as far as it came, and a cut JPEG is a picture, too.
                $isCut = $outcome === DocumentOutcome::LimitReached && ($entry->size === null ? $number === $last : $size < min($entry->size, $bytes));
                if ($isCut || ($bytes === self::PAGE_BYTES && $size >= $bytes)) {
                    @unlink($scratch . '/' . $number);
                    $worst = DocumentOutcome::LimitReached;
                }
            }
            if ($outcome !== DocumentOutcome::Damaged) {
                return $outcome === DocumentOutcome::Done ? $worst : $outcome;
            }
            $worst = DocumentOutcome::Damaged;
            $waiting = $last === null ? [] : array_filter($waiting, static fn(int $number): bool => $number > $last, ARRAY_FILTER_USE_KEY);
        }

        return $worst;
    }

    /**
     * @param array<int, ComicEntry> $entries
     *
     * @return iterable<non-empty-array<int, ComicEntry>>
     */
    private static function parts(array $entries, int $bytes): iterable
    {
        $part = [];
        $filled = 0;
        foreach ($entries as $key => $entry) {
            $size = min($entry->size ?? $bytes, $bytes);
            if ($part !== [] && $filled + $size > self::PART_BYTES) {
                yield $part;
                [$part, $filled] = [[], 0];
            }
            $part[$key] = $entry;
            $filled += $size;
        }
        if ($part !== []) {
            yield $part;
        }
    }

    private function info(string $path, string $scratch, ?ComicEntry $entry): ?string
    {
        if ($entry === null || $entry->size > self::INFO_BYTES) {
            return null;
        }
        $info = null;
        $this->unpack($path, $scratch, [$entry], self::INFO_BYTES, static function (int $key, string $file) use (&$info): void {
            $info = (string) file_get_contents($file);
        }, self::in($this->unpackSeconds));

        return $info;
    }

    private static function in(int $seconds): int
    {
        return hrtime(true) + $seconds * 1_000_000_000;
    }

    private static function secondsUntil(int $deadline, int $most): int
    {
        return max(1, min($most, (int) ceil(($deadline - hrtime(true)) / 1e9)));
    }
}
