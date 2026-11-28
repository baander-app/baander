<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Model\IntroDecision;
use App\Catalog\Application\Model\IntroPlacement;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface IntroDecisionStoreInterface
{
    public function find(Uuid $linkId): ?IntroDecision;

    /** @param list<Uuid> $linkIds
     * @return array<string, IntroDecision>
     */
    public function findForLinks(array $linkIds): array;

    public function saveManual(IntroDecision $decision): bool;

    public function saveAutomatic(IntroDecision $decision): bool;

    public function deleteAutomatic(Uuid $linkId, string $expectedHash): bool;

    /** @return array{placement: IntroPlacement, intervals: list<array{episodePublicId: string, startMs: int, endMs: int}>}|null */
    public function forPlayback(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): ?array;

    public function findPlacement(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): ?IntroPlacement;

    /** @return list<array{seasonId: string, seasonNumber: int, seriesTitle: string}> */
    public function seasons(Uuid $libraryId): array;

    public function resolveSeason(Uuid $libraryId, PublicId $seasonId): ?Uuid;

    /** @return list<array{episodePublicId: string, startMs: int, endMs: int}> */
    public function introSegmentsForPlacement(Uuid $placementId): array;

    /** @return list<IntroPlacement> */
    public function seasonPlacements(Uuid $libraryId, Uuid $seasonId): array;
}
