<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\ReadingState;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'Where the member stands in the book',
    allOf: [
        new OA\Schema(ref: BookProgressResource::class),
        new OA\Schema(
            type: 'object',
            properties: ['place' => new OA\Schema(ref: BookPlaceResource::class, nullable: true, description: 'The first character to show; null opens the book at its beginning')],
            required: ['place'],
        ),
    ],
    component: 'BookReadingResource',
)]
final class BookReadingResource extends AbstractResource
{
    /**
     * @param ReadingState $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            ...BookProgressResource::from($source->progress),
            'place' => $source->place === null ? null : BookPlaceResource::from($source->place),
        ];
    }
}
