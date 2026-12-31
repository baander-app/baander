<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\MatchingBook;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A book that holds the searched words',
    type: 'object',
    properties: [
        'book' => new OA\Schema(ref: BookResource::class),
        'passageCount' => new OA\Schema(type: 'integer', minimum: 1, description: 'In how many passages of about a page the words stand. The search in the book lists each find of them, so it can have more'),
        'finds' => new OA\Schema(type: 'array', maxItems: 3, items: new OA\Schema(ref: BookFindResource::class), description: 'The best, in the order of the book'),
    ],
    required: ['book', 'passageCount', 'finds'],
    component: 'MatchingBookResource',
)]
final class MatchingBookResource extends AbstractResource
{
    /**
     * @param MatchingBook $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'book' => BookResource::from($source->book),
            'passageCount' => $source->passages,
            'finds' => BookFindResource::collection($source->finds) |> array_values(...),
        ];
    }
}
