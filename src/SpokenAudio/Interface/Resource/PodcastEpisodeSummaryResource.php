<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\EpisodeSummary;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A podcast episode, which is one audio file',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'Names the episode and also its one file'),
        'title' => new OA\Schema(type: 'string'),
        'show' => new OA\Schema(
            type: 'object',
            properties: ['publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN), 'title' => new OA\Schema(type: 'string')],
            required: ['publicId', 'title'],
        ),
        'publishedOn' => new OA\Schema(type: 'string', format: 'date', nullable: true, description: 'The day on which it came out; null when only the year is known. A member gets null also when only the time of the file tells it, which is uncertain'),
        'year' => new OA\Schema(type: 'integer'),
        'season' => new OA\Schema(type: 'integer', nullable: true, minimum: 0),
        'number' => new OA\Schema(type: 'integer', nullable: true, minimum: 0),
        'durationMs' => new OA\Schema(type: 'integer', format: 'int64', nullable: true, minimum: 0, description: 'Null while the file is not here and the feed does not say'),
        'hasFile' => new OA\Schema(type: 'boolean', description: 'False while the server has to get the file before the episode plays, for which there is POST /api/podcasts/episodes/{publicId}/file'),
        'coverUrl' => new OA\Schema(type: 'string', nullable: true, description: 'That of the show when the episode has none'),
        'libraryPublicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
    ],
    required: ['publicId', 'title', 'show', 'publishedOn', 'year', 'season', 'number', 'durationMs', 'hasFile', 'coverUrl', 'libraryPublicId'],
    component: 'PodcastEpisodeSummaryResource',
)]
final class PodcastEpisodeSummaryResource extends AbstractResource
{
    /**
     * @param EpisodeSummary $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        $date = $source->facts->date;

        return [
            'publicId' => $source->publicId,
            'title' => $source->facts->title,
            'show' => ['publicId' => $source->showPublicId, 'title' => $source->showTitle],
            'publishedOn' => $date?->statedDay(),
            'year' => (int) $date?->year(),
            'season' => $source->facts->season,
            'number' => $source->facts->number,
            'durationMs' => $source->length,
            'hasFile' => $source->hasFile,
            'coverUrl' => $source->coverPublicId === null ? null : '/api/images/' . $source->coverPublicId . '/file',
            'libraryPublicId' => $source->libraryPublicId,
        ];
    }
}
