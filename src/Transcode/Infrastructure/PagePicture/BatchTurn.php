<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\PagePicture;

use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use Closure;
use RuntimeException;

/** The turn of one claimed batch on the slot that draws pages. It publishes them, renews the claim, and goes by who waits. */
final class BatchTurn
{
    private const int RENEW_NANOSECONDS = 1_000_000_000;

    /** Between two looks at the queue while a page is drawn; a published page brings one at once. */
    private const int ASK_NANOSECONDS = 250_000_000;

    private int $renewAt = 0;
    private int $askAt = 0;
    private bool $isOver = false;

    /** The page behind which the others follow once nobody waits for one of them. */
    private int $start;

    /** @var list<int> what pages() gave last */
    private array $order = [];

    /** @var list<int> the missing pages that readers waited for at the last look */
    private array $awaited = [];

    /** @param Closure(): bool $stopRequested */
    public function __construct(
        private readonly PagePictureBatchesInterface $batches,
        private readonly PagePictureFiles $files,
        private readonly PagePictureClaim $claim,
        private readonly Closure $stopRequested,
    ) {
        $this->start = $claim->work->batch->firstPage;
    }

    /** Whether the job has to stop, the claim lapsed, or the batch gave way to one that a reader waits for. */
    public function isOver(): bool
    {
        return $this->isOver;
    }

    /**
     * The missing pages in the order in which they are due: those that readers wait for, then the ones behind the
     * first of these, then the ones before it. Empty when every page is there, and when the turn is over.
     *
     * @return list<int>
     */
    public function pages(): array
    {
        $missing = $this->missing();
        if ($missing === [] || $this->isOver) {
            return [];
        }
        $this->ask();
        if ($this->isOver) {
            return [];
        }
        $this->start = $this->awaited[0] ?? $this->start;
        $others = array_diff($missing, $this->awaited);

        return $this->order = [
            ...$this->awaited,
            ...array_filter($others, fn (int $page): bool => $page >= $this->start),
            ...array_filter($others, fn (int $page): bool => $page < $this->start),
        ];
    }

    public function isAwaited(int $page): bool
    {
        return in_array($page, $this->awaited, true);
    }

    /**
     * Publishes what a run has finished, and tells it whether to go on. It ends for another page of the batch only
     * when nobody waits for the one in work.
     *
     * @param array<int, string> $pictures files by page number
     */
    public function follow(array $pictures = []): bool
    {
        if ($pictures !== []) {
            $this->publish($pictures);
        }
        if (!$this->holdsClaim()) {
            return false;
        }
        if (hrtime(true) >= $this->askAt) {
            $this->ask();
        }

        return !$this->isOver && ($this->awaited === [] || $this->isAwaited(array_find($this->order, $this->isMissing(...)) ?? 0));
    }

    /** @param non-empty-array<int, string> $pictures files by page number */
    public function publish(array $pictures): void
    {
        $this->assertFileUnchanged();
        foreach ($pictures as $page => $file) {
            $this->files->publish($this->claim->work->batch, $page, $file);
        }
        $this->askAt = 0;
    }

    /** Whether the job may go on with what is made as a whole and gives way to nobody. */
    public function holdsClaim(): bool
    {
        $this->isOver = $this->isOver || ($this->stopRequested)() || !$this->renew();

        return !$this->isOver;
    }

    /** The pictures get the name of the scanned content, so another content must not be drawn under it. */
    public function assertFileUnchanged(): void
    {
        $source = $this->claim->work->batch->source;
        clearstatcache(true, $source->path);
        $file = @stat($source->path);
        if ($file === false || $file['size'] !== $source->size || $file['mtime'] !== $source->modifiedAt) {
            throw new RuntimeException('the file is gone or changed since the last scan');
        }
    }

    private function renew(): bool
    {
        if (hrtime(true) < $this->renewAt) {
            return true;
        }
        $this->renewAt = hrtime(true) + self::RENEW_NANOSECONDS;

        return $this->batches->renew($this->claim);
    }

    /** Learns who waits. The turn ends when nobody waits for a missing page of this batch and somebody for another batch. */
    private function ask(): void
    {
        $demand = $this->batches->demand($this->claim);
        $this->askAt = hrtime(true) + self::ASK_NANOSECONDS;
        $missing = $this->missing();
        $this->awaited = array_values(array_intersect($missing, $demand->pages));
        $this->isOver = $missing !== [] && $this->awaited === [] && $demand->elsewhere;
    }

    /** @return list<int> */
    private function missing(): array
    {
        $batch = $this->claim->work->batch;

        return array_filter(range($batch->firstPage, $batch->lastPage), $this->isMissing(...)) |> array_values(...);
    }

    private function isMissing(int $page): bool
    {
        return !$this->files->holds($this->claim->work->batch, $page);
    }
}
