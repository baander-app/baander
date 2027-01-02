<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

/** Private process admission, separate from per-job ownership. */
interface MediaWorkerAuthorityInterface
{
    /**
     * Passes without an answer as well, while the lease that was confirmed last cannot have ended.
     *
     * @throws \RuntimeException when this boot lost the lease, or nothing confirms it any more
     */
    public function assertActive(): void;
}
