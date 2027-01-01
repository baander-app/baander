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
                'feed' => new OA\Schema(
                    type: 'object',
                    nullable: true,
                    description: 'Null for a show from a folder. New episodes of the others come by themselves',
                    properties: [
                        'isOwn' => new OA\Schema(type: 'boolean', description: 'Whether the member subscribed. They and administrators can end the subscription'),
                        'unansweredSince' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'Since when the feed has not answered, once that is longer than a day'),
                    ],
                    required: ['isOwn', 'unansweredSince'],
                ),
            ],
            required: ['description', 'choice', 'feed'],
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
            'feed' => $source->feed === null ? null : ['isOwn' => $source->feed->isOwn, 'unansweredSince' => $source->feed->unansweredSince?->format(DATE_ATOM)],
        ];
    }
}
