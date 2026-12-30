<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\EpisodeReview;
use App\SpokenAudio\Application\Query\EpisodeReviewReason;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An episode that cannot be played, or whose date only the time of its file tells',
    type: 'object',
    properties: [
        'episode' => new OA\Schema(ref: AdministeredPodcastEpisodeResource::class),
        'reason' => new OA\Schema(type: 'string', enum: [EpisodeReviewReason::class]),
    ],
    required: ['episode', 'reason'],
    component: 'PodcastEpisodeReviewResource',
)]
final class PodcastEpisodeReviewResource extends AbstractResource
{
    /**
     * @param EpisodeReview $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return ['episode' => AdministeredPodcastEpisodeResource::from($source->episode), 'reason' => $source->reason->value];
    }
}
