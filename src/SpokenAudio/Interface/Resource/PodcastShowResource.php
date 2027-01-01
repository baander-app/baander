<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ShowSummary;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A podcast show, which is a folder of the library or comes from a feed',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'title' => new OA\Schema(type: 'string'),
        'author' => new OA\Schema(type: 'string', nullable: true),
        'episodeCount' => new OA\Schema(type: 'integer', minimum: 0, description: 'The episodes that are there, and those that the server can get'),
        'latestOn' => new OA\Schema(type: 'string', format: 'date', nullable: true, description: 'The day of the newest episode; null when only its year is known, or when only the time of its file tells the day'),
        'latestYear' => new OA\Schema(type: 'integer', nullable: true, description: 'The year of the newest episode; null for a show without episodes'),
        'coverUrl' => new OA\Schema(type: 'string', nullable: true),
        'libraryPublicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
    ],
    required: ['publicId', 'title', 'author', 'episodeCount', 'latestOn', 'latestYear', 'coverUrl', 'libraryPublicId'],
    component: 'PodcastShowResource',
)]
final class PodcastShowResource extends AbstractResource
{
    /**
     * @param ShowSummary $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'title' => $source->facts->title,
            'author' => $source->facts->author,
            'episodeCount' => $source->episodeCount,
            'latestOn' => $source->latest?->source === DateSource::File ? null : $source->latest?->statedDay(),
            'latestYear' => $source->latest?->year(),
            'coverUrl' => $source->coverPublicId === null ? null : '/api/images/' . $source->coverPublicId . '/file',
            'libraryPublicId' => $source->libraryPublicId,
        ];
    }
}
