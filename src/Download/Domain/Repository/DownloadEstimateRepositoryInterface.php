<?php

declare(strict_types=1);

namespace App\Download\Domain\Repository;

use App\Download\Domain\Model\DownloadEstimate;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface DownloadEstimateRepositoryInterface
{
    public function add(DownloadEstimate $estimate): void;

    public function findByPublicId(PublicId $publicId): ?DownloadEstimate;

    /**
     * Locks every estimate of the member FOR UPDATE in ID order and returns them as locked. Requires
     * an open transaction. A caller that locks the member's downloads too locks them first.
     *
     * @return list<DownloadEstimate>
     */
    public function lockOwnedBy(Uuid $userId): array;

    /**
     * Writes the state and reason the estimate holds, fenced by the generation it was read at;
     * meant for an estimate the caller locked.
     *
     * @return bool false when a claim came first or the estimate is gone
     */
    public function save(DownloadEstimate $estimate): bool;
}
