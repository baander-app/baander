<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentPages;
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Document\PdfPageWords;
use App\Transcode\Application\Port\Document\PdfText;
use Closure;
use LogicException;
use Throwable;

/** Draws a page per report, as the real program does on a slow server, and ends where it is told to. */
final class ScriptedPdfDocuments implements PdfDocumentPortInterface
{
    /** @var list<array{int, int}> the first and last page of every run */
    public array $runs = [];

    /** @var array<int, DocumentOutcome> how a run ends that reaches the page */
    public array $endings = [];

    /** @var array<int, Closure(): void> what happens to the file before a run draws the page */
    public array $beforePage = [];

    /** @var array<int, float> how long a page takes that is not there at once; the run reports meanwhile */
    public array $secondsPerPage = [];

    /** @var list<int> the pages without words */
    public array $empty = [];

    /** The pages a run finishes before it reaches the time limit. */
    public int $pagesPerRun = PHP_INT_MAX;

    public int $bytes = 100;
    public ?Throwable $error = null;

    #[\Override]
    public function pages(string $path): DocumentPages
    {
        throw new LogicException('Not scripted.');
    }

    #[\Override]
    public function text(string $path, int $pageCount): PdfText
    {
        throw new LogicException('Not scripted.');
    }

    #[\Override]
    public function cover(string $path, int $width): DocumentCover
    {
        throw new LogicException('Not scripted.');
    }

    #[\Override]
    public function draw(string $path, int $first, int $last, int $width, string $directory, callable $follow): ?DocumentOutcome
    {
        $this->runs[] = [$first, $last];
        if ($this->error !== null) {
            throw $this->error;
        }
        foreach (range($first, $last) as $count => $page) {
            if ($count >= $this->pagesPerRun) {
                return DocumentOutcome::LimitReached;
            }
            if (isset($this->endings[$page])) {
                return $this->endings[$page];
            }
            ($this->beforePage[$page] ?? null)?->__invoke();
            for ($readyAt = microtime(true) + ($this->secondsPerPage[$page] ?? 0.0); microtime(true) < $readyAt; usleep(20_000)) {
                if (!$follow([])) {
                    return null;
                }
            }
            $file = $directory . '/page-' . $page . '.jpg';
            $picture = fopen($file, 'xb');
            ftruncate($picture, $this->bytes);
            fclose($picture);
            if (!$follow([$page => $file])) {
                return null;
            }
        }

        return DocumentOutcome::Done;
    }

    #[\Override]
    public function recognize(string $path, int $page): PdfPageWords
    {
        throw new LogicException('Not scripted.');
    }

    /** Every page has its number as its only word, except those of `$empty`. */
    #[\Override]
    public function words(string $path, int $first, int $last, string $directory, callable $follow, callable $keep): ?DocumentOutcome
    {
        $this->runs[] = [$first, $last];
        if (!$follow()) {
            return null;
        }
        foreach (range($first, $last) as $page) {
            if (isset($this->endings[$page])) {
                return $this->endings[$page];
            }
            ($this->beforePage[$page] ?? null)?->__invoke();
        }
        foreach (range($first, $last) as $page) {
            $keep($page, in_array($page, $this->empty, true) ? [] : [['text' => 'side ' . $page, 'box' => [1, 2, 3, 4], 'line' => 0, 'block' => 0]]);
        }

        return DocumentOutcome::Done;
    }
}
