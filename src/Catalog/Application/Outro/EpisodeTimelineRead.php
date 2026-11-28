<?php

declare(strict_types=1);

namespace App\Catalog\Application\Outro;

use App\Catalog\Application\Intro\EpisodeChapterOwnership;
use App\Catalog\Application\Port\EpisodeTimelineReadInterface;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Application\Port\OutroDecisionStoreInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class EpisodeTimelineRead implements EpisodeTimelineReadInterface
{
    private const string QUALIFIED_EVIDENCE_VERSION = 'outro-audio-visual-v2';

    public function __construct(
        private IntroDecisionStoreInterface $placements,
        private OutroDecisionStoreInterface $decisions,
        private bool $fingerprintQualified = OutroDetector::FINGERPRINT_QUALIFIED,
        private string $qualifiedVersion = self::QUALIFIED_EVIDENCE_VERSION,
    ) {
    }

    public function forPlayback(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): ?array
    {
        $placement = $this->placements->findPlacement($episodeId, $videoId, $scope);
        if ($placement === null) {
            return null;
        }
        $decision = $this->decisions->find($placement->linkId);
        $credits = null;
        if ($decision !== null && $decision->fileHash === $placement->fileHash
            && ($decision->source === 'chapter' || $this->fingerprintQualified)
            && $decision->evidenceVersion === OutroDetector::VERSION
            && $decision->evidenceVersion === $this->qualifiedVersion
            && hash_equals($decision->evidenceHash, OutroEvidence::hash($placement))) {
            $credits = $decision->startMs;
        }
        $ranges = [];
        if ($placement->durationMs !== null && $placement->durationMs > 0) {
            if (count($placement->fileEpisodes) === 1) {
                $ranges[] = ['episodePublicId' => $episodeId->toString(), 'startMs' => 0, 'endMs' => $placement->durationMs];
            } else {
                foreach (new EpisodeChapterOwnership()->resolve($placement->probe['chapters'] ?? [], $placement->fileEpisodes, $placement->durationMs) as $range) {
                    $publicId = $placement->episodePublicIds[$range['episodeId']] ?? null;
                    if ($publicId !== null) {
                        $ranges[] = ['episodePublicId' => $publicId, 'startMs' => $range['startMs'], 'endMs' => $range['endMs']];
                    }
                }
            }
        }
        $current = array_find($ranges, static fn (array $range): bool => $range['episodePublicId'] === $episodeId->toString());
        if ($current === null || ($credits !== null && ($credits < $current['startMs'] || $credits >= $current['endMs']))) {
            $credits = null;
        }

        return ['episodePublicId' => $episodeId->toString(), 'videoPublicId' => $videoId->toString(),
            'fileHash' => $placement->fileHash, 'creditsStartMs' => $credits,
            'episodeStartMs' => $current['startMs'] ?? null, 'episodeEndMs' => $current['endMs'] ?? null,
            'ranges' => $ranges];
    }
}
