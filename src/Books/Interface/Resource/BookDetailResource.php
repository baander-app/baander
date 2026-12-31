<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\BookDetail;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A book with what a reader needs beside its files',
    allOf: [
        new OA\Schema(ref: BookResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'description' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text, with line breaks'),
                'rightToLeft' => new OA\Schema(type: 'boolean', description: 'Whether the pages turn from left to right'),
                'revision' => new OA\Schema(type: 'string', nullable: true, description: 'Names the text whose characters all places here count, and the files prepared from it; null unless the book is readable'),
                'characterCount' => new OA\Schema(type: 'integer', minimum: 0, description: 'Of the sections that are linear'),
                'sections' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookSectionResource::class), description: 'In the order of reading; empty unless the book is readable'),
                'chapters' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookChapterResource::class), description: 'The contents, in the order of the book'),
                'backMatter' => new OA\Schema(ref: BookPlaceResource::class, nullable: true, description: 'Where the notes, the index and the like begin, when the book says so'),
                'canDownload' => new OA\Schema(type: 'boolean', description: 'Whether the member may save the original file'),
                'reading' => new OA\Schema(ref: BookReadingResource::class),
            ],
            required: ['description', 'rightToLeft', 'revision', 'characterCount', 'sections', 'chapters', 'backMatter', 'canDownload', 'reading'],
        ),
    ],
    component: 'BookDetailResource',
)]
final class BookDetailResource extends AbstractResource
{
    /**
     * @param BookDetail $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            ...BookResource::from($source->summary),
            'description' => $source->summary->facts->description,
            'rightToLeft' => $source->layout->isRightToLeft,
            'revision' => $source->revision,
            'characterCount' => $source->layout->characterCount(),
            'sections' => BookSectionResource::collection($source->layout->sections) |> array_values(...),
            'chapters' => BookChapterResource::collection($source->layout->chapters) |> array_values(...),
            'backMatter' => $source->layout->backMatter === null ? null : BookPlaceResource::from($source->layout->backMatter),
            'canDownload' => $source->canDownload,
            'reading' => BookReadingResource::from($source->reading),
        ];
    }
}
