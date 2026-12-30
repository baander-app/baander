<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\HeardShow;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A podcast show as a member sees it',
    allOf: [
        new OA\Schema(ref: PodcastShowResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'description' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text, with line breaks'),
                'choice' => new OA\Schema(ref: PodcastShowChoiceResource::class),
            ],
            required: ['description', 'choice'],
        ),
    ],
    component: 'PodcastShowDetailResource',
)]
final class PodcastShowDetailResource extends AbstractResource
{
    /**
     * @param HeardShow $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            ...PodcastShowResource::from($source->summary),
            'description' => $source->summary->facts->description,
            'choice' => PodcastShowChoiceResource::from($source->choice),
        ];
    }
}
