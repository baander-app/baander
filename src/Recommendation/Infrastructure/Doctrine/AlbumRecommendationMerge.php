<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine;

use App\Recommendation\Application\Port\AlbumRecommendationMergePortInterface;
use App\Recommendation\Domain\ValueObject\RecommendationType;
use App\Shared\Domain\Model\Uuid;

final readonly class AlbumRecommendationMerge implements AlbumRecommendationMergePortInterface
{
    public function __construct(
        private ItemRecommendations $recommendations,
    ) {
    }

    #[\Override]
    public function lock(Uuid $source, array $folds): void
    {
        $this->recommendations->lock([
            [RecommendationType::album(), $source],
            ...array_map(static fn (array $fold): array => [RecommendationType::song(), $fold[0]], $folds),
        ]);
    }

    #[\Override]
    public function merge(Uuid $source, Uuid $target, array $folds): void
    {
        $this->recommendations->move([
            [RecommendationType::album(), $source, $target],
            ...array_map(static fn (array $fold): array => [RecommendationType::song(), ...$fold], $folds),
        ]);
    }
}
