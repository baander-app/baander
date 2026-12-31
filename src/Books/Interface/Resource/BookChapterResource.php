<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Domain\ValueObject\Chapter;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An entry of the contents. It begins at its place and ends where the next one begins',
    type: 'object',
    properties: [
        'title' => new OA\Schema(type: 'string'),
        'depth' => new OA\Schema(type: 'integer', minimum: 0),
        'place' => new OA\Schema(ref: BookPlaceResource::class, nullable: true, description: 'Null for a heading that leads nowhere'),
    ],
    required: ['title', 'depth', 'place'],
    component: 'BookChapterResource',
)]
final class BookChapterResource extends AbstractResource
{
    /**
     * @param Chapter $source
     *
     * @return array{title: string, depth: int, place: array{section: int, character: int}|null}
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'title' => $source->title,
            'depth' => $source->depth,
            'place' => $source->place === null ? null : BookPlaceResource::from($source->place),
        ];
    }
}
