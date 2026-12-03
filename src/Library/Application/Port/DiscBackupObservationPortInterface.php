<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\Message\DiscBackupObserved;
use App\Shared\Domain\Model\Uuid;

interface DiscBackupObservationPortInterface
{
    public function hasPresent(Uuid $libraryId): bool;

    /**
     * Reconciles a completed scan inside its lease-guarded transaction.
     * Presence records discovery and requires a separate content probe for playback.
     * Metadata is retained only for paths confirmed by this scan.
     *
     * @param list<DiscCandidate> $candidates
     * @param array<string, array{format: 'dvd'|'bluray', titles: list<array{key: string, number: int, duration: float, chapters: list<array{number: int, start: float, end: float}>, entryPoints?: list<array{search: float, start: float}>|list<array{offset: int, start: float}>, keyframeGap?: float, linear?: bool}>}> $probeMetadataByPath
     * @return list<DiscBackupObserved> every observation of the library after reconciliation, by path
     *
     * @phpstan-impure
     */
    public function reconcile(Uuid $libraryId, array $candidates, array $probeMetadataByPath = []): array;
}
