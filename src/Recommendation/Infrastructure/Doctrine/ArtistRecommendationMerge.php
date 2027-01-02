<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine;

use App\Recommendation\Application\Port\ArtistRecommendationMergePortInterface;
use App\Recommendation\Domain\ValueObject\RecommendationType;
use App\Shared\Domain\Model\Uuid;

final readonly class ArtistRecommendationMerge implements ArtistRecommendationMergePortInterface
{
    public function __construct(
        private ItemRecommendations $recommendations,
    ) {
    }

    #[\Override]
    public function lock(array $artistIds): void
    {
        $this->recommendations->lock(array_map(static fn (Uuid $artist): array => [RecommendationType::artist(), $artist], $artistIds));
    }

    #[\Override]
    public function merge(Uuid $source, Uuid $target): void
    {
        if ($this->recommendations->lock([[RecommendationType::artist(), $source]])) {
            $this->recommendations->move([[RecommendationType::artist(), $source, $target]]);
        }
    }

    #[\Override]
    public function remove(Uuid $artist): void
    {
        $this->recommendations->delete(RecommendationType::artist(), $artist);
    }
}
