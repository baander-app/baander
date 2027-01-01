<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\EpisodeDetail;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A podcast episode with its file and with what administrators corrected',
    allOf: [
        new OA\Schema(ref: PodcastEpisodeSummaryResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'description' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text, with line breaks'),
                'dateSource' => new OA\Schema(type: 'string', enum: [DateSource::class], description: 'What tells the date. That of a `file` is the time at which it was written, which is uncertain'),
                'guid' => new OA\Schema(type: 'string', nullable: true, description: 'The ID that the feed gives the episode'),
                'path' => new OA\Schema(type: 'string', description: 'Below the folder of the library; empty for an episode without a file'),
                'size' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
                'condition' => new OA\Schema(type: 'string', enum: [AudioCondition::class], description: 'Why the file cannot be played: a `damaged` one holds no audio of a known length, an `unsupported` one another format, and for an `awaited` one the server has no file'),
                'available' => new OA\Schema(type: 'boolean', description: 'Whether the last scan found the file'),
                'corrected' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string', enum: [EpisodeField::class]), description: 'The fields that no scan changes any more'),
            ],
            required: ['description', 'dateSource', 'guid', 'path', 'size', 'condition', 'available', 'corrected'],
        ),
    ],
    component: 'AdministeredPodcastEpisodeResource',
)]
final class AdministeredPodcastEpisodeResource extends AbstractResource
{
    /**
     * @param EpisodeDetail $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            ...PodcastEpisodeSummaryResource::from($source->summary),
            'description' => $source->summary->facts->description,
            'dateSource' => $source->summary->facts->date?->source->value,
            'guid' => $source->summary->facts->guid,
            'path' => $source->path,
            'size' => $source->size,
            'condition' => $source->condition->value,
            'available' => $source->available,
            'corrected' => array_column($source->corrected, 'value'),
        ];
    }
}
