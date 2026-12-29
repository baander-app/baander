<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Transcode\Application\Port\Pdf\PdfCover;
use App\Transcode\Application\Port\Pdf\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use App\Transcode\Application\Port\Pdf\PdfPages;
use App\Transcode\Application\Port\Pdf\PdfText;
use Closure;
use LogicException;
use Throwable;

/** Draws a page per report, as the real program does on a slow server, and ends where it is told to. */
final class ScriptedPdfDocuments implements PdfDocumentPortInterface
{
    /** @var list<array{int, int}> the first and last page of every run */
    public array $runs = [];

    /** @var array<int, PdfOutcome> how a run ends that reaches the page */
    public array $endings = [];

    /** @var array<int, Closure(): void> what happens to the file before a run draws the page */
    public array $beforePage = [];

    /** The pages a run finishes before it reaches the time limit. */
    public int $pagesPerRun = PHP_INT_MAX;

    public int $bytes = 100;
    public ?Throwable $error = null;

    #[\Override]
    public function pages(string $path): PdfPages
    {
        throw new LogicException('Not scripted.');
    }

    #[\Override]
    public function text(string $path, int $pageCount): PdfText
    {
        throw new LogicException('Not scripted.');
    }

    #[\Override]
    public function cover(string $path, int $width): PdfCover
    {
        throw new LogicException('Not scripted.');
    }

    #[\Override]
    public function draw(string $path, int $first, int $last, int $width, string $directory, callable $follow): ?PdfOutcome
    {
        $this->runs[] = [$first, $last];
        if ($this->error !== null) {
            throw $this->error;
        }
        foreach (range($first, $last) as $count => $page) {
            if ($count >= $this->pagesPerRun) {
                return PdfOutcome::LimitReached;
            }
            if (isset($this->endings[$page])) {
                return $this->endings[$page];
            }
            ($this->beforePage[$page] ?? null)?->__invoke();
            $file = $directory . '/page-' . $page . '.jpg';
            $picture = fopen($file, 'xb');
            ftruncate($picture, $this->bytes);
            fclose($picture);
            if (!$follow([$page => $file])) {
                return null;
            }
        }

        return PdfOutcome::Done;
    }
}
