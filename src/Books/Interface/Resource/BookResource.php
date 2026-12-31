<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\BookSummary;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A book as lists show it',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'title' => new OA\Schema(type: 'string'),
        'authors' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string')),
        'series' => new OA\Schema(type: 'string', nullable: true),
        'seriesNumber' => new OA\Schema(type: 'string', nullable: true, example: '2.5', description: 'The number of the book in the series'),
        'year' => new OA\Schema(type: 'integer', nullable: true, minimum: 1000, maximum: 9999),
        'publisher' => new OA\Schema(type: 'string', nullable: true),
        'language' => new OA\Schema(type: 'string', nullable: true, example: 'da', description: 'A language tag'),
        'coverUrl' => new OA\Schema(type: 'string', nullable: true),
        'state' => new OA\Schema(
            type: 'string',
            enum: self::STATES,
            description: 'Why the book can or cannot be opened: `damaged` files cannot be read, `protected` ones are protected against copying, `unsupported` means that this server cannot open such files safely, and `unavailable`, which only administrators see, that no file is there',
        ),
        'loved' => new OA\Schema(type: 'boolean', description: 'Whether the member loves the book'),
        'reading' => new OA\Schema(ref: BookProgressResource::class),
        'libraryPublicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
    ],
    required: ['publicId', 'title', 'authors', 'series', 'seriesNumber', 'year', 'publisher', 'language', 'coverUrl', 'state', 'loved', 'reading', 'libraryPublicId'],
    component: 'BookResource',
)]
final class BookResource extends AbstractResource
{
    public const array STATES = ['readable', 'damaged', 'protected', 'unsupported', 'unavailable'];

    /**
     * @param BookSummary $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'title' => $source->facts->title,
            'authors' => $source->facts->authors,
            'series' => $source->facts->series,
            'seriesNumber' => $source->facts->number,
            'year' => $source->facts->year,
            'publisher' => $source->facts->publisher,
            'language' => $source->facts->language,
            'coverUrl' => $source->coverPublicId === null ? null : '/api/images/' . $source->coverPublicId . '/file',
            'state' => $source->condition->value ?? 'unavailable',
            'loved' => $source->isLoved,
            'reading' => BookProgressResource::from($source->reading),
            'libraryPublicId' => $source->libraryPublicId,
        ];
    }
}
