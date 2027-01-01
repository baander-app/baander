<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Transcode\Application\Port\Document\ComicArchivePortInterface;
use App\Transcode\Application\Port\Document\ComicPages;
use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use Closure;
use LogicException;

/** Draws every page except the broken ones, and reports each as soon as it is there. */
final class ScriptedComicArchives implements ComicArchivePortInterface
{
    /** @var list<non-empty-list<int>> the pages of every run, in their order */
    public array $runs = [];

    /** @var list<int> */
    public array $broken = [];

    /** @var array<int, Closure(): void> what happens before a run draws the page */
    public array $beforePage = [];

    #[\Override]
    public function read(string $path): ComicPages
    {
        throw new LogicException('Not scripted.');
    }

    #[\Override]
    public function cover(string $path, int $width): DocumentCover
    {
        throw new LogicException('Not scripted.');
    }

    #[\Override]
    public function draw(string $path, array $pages, int $width, string $directory, callable $follow): ?DocumentOutcome
    {
        $this->runs[] = $pages;
        foreach (array_diff($pages, $this->broken) as $page) {
            ($this->beforePage[$page] ?? null)?->__invoke();
            file_put_contents($directory . '/page-' . $page . '.jpg', 'picture');
            if (!$follow([$page => $directory . '/page-' . $page . '.jpg'])) {
                return null;
            }
        }

        return array_intersect($pages, $this->broken) === [] ? DocumentOutcome::Done : DocumentOutcome::Damaged;
    }
}
