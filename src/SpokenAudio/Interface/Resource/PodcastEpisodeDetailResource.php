<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ListenedEpisodeDetail;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A podcast episode with its description and chapters',
    allOf: [
        new OA\Schema(ref: PodcastEpisodeResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'description' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text, with line breaks'),
                'chapters' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookChapterResource::class)),
            ],
            required: ['description', 'chapters'],
        ),
    ],
    component: 'PodcastEpisodeDetailResource',
)]
final class PodcastEpisodeDetailResource extends AbstractResource
{
    /**
     * @param ListenedEpisodeDetail $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            ...PodcastEpisodeResource::from($source->episode),
            'description' => $source->episode->summary->facts->description,
            'chapters' => AudiobookChapterResource::collection($source->chapters) |> array_values(...),
        ];
    }
}
