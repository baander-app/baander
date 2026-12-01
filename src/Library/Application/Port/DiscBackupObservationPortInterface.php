<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Application\DTO\DiscCandidate;
use App\Shared\Domain\Model\Uuid;

interface DiscBackupObservationPortInterface
{
    public function hasPresent(Uuid $libraryId): bool;

    /**
     * Reconciles a completed scan inside its lease-guarded transaction.
     * Presence records discovery and requires a separate content probe for playback.
     *
     * @param list<DiscCandidate> $candidates
     */
    public function reconcile(Uuid $libraryId, array $candidates): void;
}
