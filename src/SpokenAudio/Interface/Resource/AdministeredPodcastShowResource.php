<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ShowDetail;
use App\SpokenAudio\Domain\ValueObject\ShowField;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A podcast show with what administrators corrected',
    allOf: [
        new OA\Schema(ref: PodcastShowResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'description' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text, with line breaks'),
                'feedUrl' => new OA\Schema(type: 'string', nullable: true, description: 'The address of the feed that the files name. It can hold a key of the subscriber'),
                'folder' => new OA\Schema(type: 'string', nullable: true, description: 'Below the folder of the library; null while another show has it, and for one that comes from a feed'),
                'feed' => new OA\Schema(ref: PodcastSubscriptionResource::class, nullable: true),
                'corrected' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string', enum: [ShowField::class]), description: 'The fields that no scan changes any more'),
            ],
            required: ['description', 'feedUrl', 'folder', 'feed', 'corrected'],
        ),
    ],
    component: 'AdministeredPodcastShowResource',
)]
final class AdministeredPodcastShowResource extends AbstractResource
{
    /**
     * @param ShowDetail $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            ...PodcastShowResource::from($source->summary),
            'description' => $source->summary->facts->description,
            'feedUrl' => $source->summary->facts->feedUrl,
            'folder' => $source->folder,
            'feed' => $source->feed === null ? null : PodcastSubscriptionResource::from($source->feed),
            'corrected' => array_column($source->corrected, 'value'),
        ];
    }
}
