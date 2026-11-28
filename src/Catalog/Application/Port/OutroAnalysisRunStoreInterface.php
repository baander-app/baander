<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface OutroAnalysisRunStoreInterface
{
    public function requestSeason(Uuid $libraryId, Uuid $seasonId): void;

    /**
     * @return array<string, mixed>|null
     * @phpstan-impure
     */
    public function claim(?string $library = null, ?string $season = null): ?array;
    /**
     * @param array<string, mixed> $claim
     * @phpstan-impure
     */
    public function current(array $claim): bool;
    /**
     * @param array<string, mixed> $claim
     * @param array<string, mixed> $state
     * @param array<string, array{source:string,startMs:int}|null> $results
     */
    public function finish(array $claim, array $state, bool $complete, array $results): bool;
    /** @param array<string, mixed> $claim */
    public function release(array $claim, bool $cancelled = false, bool $discardProgress = false): void;
    /**
     * @param array<string, mixed> $claim
     * @return list<int>
     */
    public function loadWindow(array $claim, string $key): array;

    public function pending(): bool;

    /**
     * @return array{pending: bool, ready: bool}
     * @phpstan-impure
     */
    public function status(string $library, string $season): array;
}
