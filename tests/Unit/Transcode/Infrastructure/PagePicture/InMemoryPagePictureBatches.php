<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureDemand;
use App\Transcode\Application\DTO\PagePictureRequest;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use Closure;

/** The queue of page pictures over an array; a claim holds until its batch ends. */
final class InMemoryPagePictureBatches implements PagePictureBatchesInterface
{
    /** @var array<string, PagePictureWork> */
    public array $works = [];

    /** @var array<string, string> the token of the claim, by batch */
    public array $claims = [];

    /** @var array<string, array<string, int>> the page that each request waits for, by batch and token */
    public array $waiting = [];

    /** @var (Closure(string): void)|null runs before each look of a reader, as a worker beside the reader would */
    public ?Closure $beforeWatch = null;

    public int $renewals = 0;

    public int $cleanups = 0;

    #[\Override]
    public function admit(PagePictureBatch $batch): void
    {
        $this->works[$batch->key()] ??= new PagePictureWork($batch, 0);
    }

    #[\Override]
    public function join(PagePictureRequest $request): void
    {
        $this->admit($request->batch);
        $this->waiting[$request->batch->key()][$request->token] = $request->page;
    }

    #[\Override]
    public function watch(PagePictureRequest $request): ?PagePictureWork
    {
        $key = $request->batch->key();
        $this->beforeWatch?->__invoke($key);
        if (!isset($this->works[$key])) {
            return null;
        }
        $this->waiting[$key][$request->token] = $request->page;

        return $this->works[$key];
    }

    #[\Override]
    public function leave(PagePictureRequest $request): void
    {
        unset($this->waiting[$request->batch->key()][$request->token]);
    }

    #[\Override]
    public function demand(PagePictureClaim $claim): PagePictureDemand
    {
        $key = $claim->work->batch->key();
        $others = array_filter(
            $this->pending(PHP_INT_MAX),
            fn (PagePictureWork $work): bool => ($this->waiting[$work->batch->key()] ?? []) !== [],
        );

        return new PagePictureDemand(array_values($this->waiting[$key] ?? []), $others !== []);
    }

    #[\Override]
    public function pending(int $limit): array
    {
        $free = array_filter(
            $this->works,
            fn (PagePictureWork $work): bool => !$work->failed && !isset($this->claims[$work->batch->key()]),
        );

        return array_slice(array_values($free), 0, $limit);
    }

    #[\Override]
    public function removeAbandoned(): void
    {
        ++$this->cleanups;
    }

    #[\Override]
    public function claim(string $key, MediaWorkerIdentity $worker): ?PagePictureClaim
    {
        $work = $this->works[$key] ?? null;
        if ($work === null || $work->failed || isset($this->claims[$key])) {
            return null;
        }
        $this->works[$key] = new PagePictureWork($work->batch, $work->generation + 1);
        $this->claims[$key] = 'claim-' . $this->works[$key]->generation;

        return new PagePictureClaim($this->works[$key], $this->claims[$key]);
    }

    #[\Override]
    public function renew(PagePictureClaim $claim): bool
    {
        ++$this->renewals;

        return $this->owns($claim);
    }

    #[\Override]
    public function complete(PagePictureClaim $claim): bool
    {
        if (!$this->owns($claim)) {
            return false;
        }
        $this->finish($claim->work->batch);

        return true;
    }

    #[\Override]
    public function defer(PagePictureClaim $claim): bool
    {
        if (!$this->owns($claim)) {
            return false;
        }
        unset($this->claims[$claim->work->batch->key()]);

        return true;
    }

    #[\Override]
    public function fail(PagePictureClaim $claim, ?DocumentOutcome $outcome): bool
    {
        if (!$this->owns($claim)) {
            return false;
        }
        $key = $claim->work->batch->key();
        $this->works[$key] = new PagePictureWork($claim->work->batch, $claim->work->generation, true, $outcome);
        unset($this->claims[$key]);

        return true;
    }

    #[\Override]
    public function reopen(PagePictureWork $failed, PagePictureBatch $batch): bool
    {
        $current = $this->works[$batch->key()] ?? null;
        if ($current?->failed !== true || $current->generation !== $failed->generation) {
            return false;
        }
        $this->works[$batch->key()] = new PagePictureWork($batch, $current->generation);

        return true;
    }

    public function finish(PagePictureBatch $batch): void
    {
        unset($this->works[$batch->key()], $this->claims[$batch->key()], $this->waiting[$batch->key()]);
    }

    private function owns(PagePictureClaim $claim): bool
    {
        return ($this->claims[$claim->work->batch->key()] ?? null) === $claim->token;
    }
}
