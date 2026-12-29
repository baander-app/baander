<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\AudiobookSummary;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'One recording of a book, in one file or in many',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'title' => new OA\Schema(type: 'string'),
        'subtitle' => new OA\Schema(type: 'string', nullable: true),
        'authors' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string')),
        'narrators' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string')),
        'series' => new OA\Schema(type: 'string', nullable: true),
        'seriesPlace' => new OA\Schema(type: 'string', nullable: true, example: '2.5', description: 'The place in the series'),
        'year' => new OA\Schema(type: 'integer', nullable: true, minimum: 1000, maximum: 9999),
        'durationMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0, description: 'The length of all files that play'),
        'coverUrl' => new OA\Schema(type: 'string', nullable: true),
        'available' => new OA\Schema(type: 'boolean', description: 'Whether the last scan found a file of the book'),
        'libraryPublicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
    ],
    required: ['publicId', 'title', 'subtitle', 'authors', 'narrators', 'series', 'seriesPlace', 'year', 'durationMs', 'coverUrl', 'available', 'libraryPublicId'],
    component: 'AudiobookSummaryResource',
)]
final class AudiobookSummaryResource extends AbstractResource
{
    /**
     * @param AudiobookSummary $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'title' => $source->facts->title,
            'subtitle' => $source->facts->subtitle,
            'authors' => $source->facts->authors,
            'narrators' => $source->facts->narrators,
            'series' => $source->facts->series,
            'seriesPlace' => $source->facts->place,
            'year' => $source->facts->year,
            'durationMs' => $source->length,
            'coverUrl' => $source->coverPublicId === null ? null : '/api/images/' . $source->coverPublicId . '/file',
            'available' => $source->available,
            'libraryPublicId' => $source->libraryPublicId,
        ];
    }
}
