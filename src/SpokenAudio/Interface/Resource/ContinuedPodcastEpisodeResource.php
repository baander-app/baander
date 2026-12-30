<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ListenedEpisode;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An episode to continue with',
    allOf: [
        new OA\Schema(ref: PodcastEpisodeResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'isNext' => new OA\Schema(type: 'boolean', description: 'Whether it was not started, and follows the episode that the member finished last in a show with the oldest episode first'),
            ],
            required: ['isNext'],
        ),
    ],
    component: 'ContinuedPodcastEpisodeResource',
)]
final class ContinuedPodcastEpisodeResource extends AbstractResource
{
    /**
     * @param ListenedEpisode $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [...PodcastEpisodeResource::from($source), 'isNext' => $source->isNext];
    }
}
