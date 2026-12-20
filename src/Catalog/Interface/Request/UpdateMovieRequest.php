<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'title' => new OA\Schema(
            type: 'string',
            nullable: true,
            example: 'Updated Movie Title',
            default: null,
        ),
        'year' => new OA\Schema(
            type: 'integer',
            nullable: true,
            example: 2024,
            default: null,
        ),
        'summary' => new OA\Schema(
            type: 'string',
            nullable: true,
            default: null,
        ),
        'overview' => new OA\Schema(
            type: 'string',
            nullable: true,
            default: null,
        ),
        'tagline' => new OA\Schema(
            type: 'string',
            nullable: true,
            default: null,
        ),
        'runtime' => new OA\Schema(
            description: 'Runtime in minutes',
            type: 'integer',
            minimum: 0,
            nullable: true,
            default: null,
        ),
        'rating' => new OA\Schema(
            description: 'Rating from 0 to 10',
            type: 'number',
            format: 'float',
            minimum: 0,
            maximum: 10,
            nullable: true,
            default: null,
        ),
        'originalLanguage' => new OA\Schema(
            description: 'Original language code, such as en',
            type: 'string',
            nullable: true,
            default: null,
        ),
        'releaseDate' => new OA\Schema(
            description: 'Release date as YYYY-MM-DD',
            type: 'string',
            format: 'date',
            nullable: true,
            default: null,
        ),
        'lockedFields' => new OA\Schema(
            description: 'Full list of locked field names. Replaces the existing list.',
            type: 'array',
            nullable: true,
            items: new OA\Schema(type: 'string'),
            default: null,
        ),
        'clearFields' => new OA\Schema(
            description: 'Nullable fields to clear, by field name.',
            type: 'array',
            nullable: true,
            items: new OA\Schema(
                type: 'string',
                enum: ['year', 'summary', 'overview', 'tagline', 'runtime', 'rating', 'originalLanguage', 'releaseDate'],
            ),
            default: null,
        ),
    ],
    component: 'UpdateMovieRequest',
)]
final readonly class UpdateMovieRequest
{
    /**
     * @param string[]|null $lockedFields
     * @param string[]|null $clearFields
     */
    public function __construct(
        public ?string $title = null,
        public ?int $year = null,
        public ?string $summary = null,
        public ?string $overview = null,
        public ?string $tagline = null,
        public ?int $runtime = null,
        public ?float $rating = null,
        public ?string $originalLanguage = null,
        public ?string $releaseDate = null,
        public ?array $lockedFields = null,
        public ?array $clearFields = null,
    ) {
    }
}
