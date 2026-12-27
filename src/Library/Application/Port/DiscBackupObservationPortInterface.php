<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\Message\DiscBackupObserved;
use App\Shared\Domain\Model\Uuid;

interface DiscBackupObservationPortInterface
{
    /** @return array<string, bool> relative path => whether the last scan that could judge the backup found it */
    public function findKnownPaths(Uuid $libraryId): array;

    /**
     * Reconciles a completed scan inside its lease-guarded transaction.
     * Presence records discovery and requires a separate content probe for playback.
     * Metadata is retained only for paths confirmed by this scan, and for kept paths. A backup
     * that is neither a candidate nor kept becomes absent.
     *
     * @param list<DiscCandidate> $candidates
     * @param array<string, array{format: 'dvd'|'bluray', titles: list<array{key: string, number: int, duration: float, chapters: list<array{number: int, start: float, end: float}>, entryPoints?: list<array{search: float, start: float}>|list<array{offset: int, start: float}>, keyframeGap?: float, linear?: bool}>}> $probeMetadataByPath
     * @param list<string> $keptPaths relative paths the scan could not judge, which keep their last observation
     * @return list<DiscBackupObserved> every observation of the library after reconciliation except the kept ones, by path
     *
     * @phpstan-impure
     */
    public function reconcile(Uuid $libraryId, array $candidates, array $probeMetadataByPath = [], array $keptPaths = []): array;
}
