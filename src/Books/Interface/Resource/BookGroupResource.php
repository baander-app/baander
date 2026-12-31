<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\BookGroup;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An author or a series. Its name, in any spelling, lists its books at /api/books',
    type: 'object',
    properties: [
        'name' => new OA\Schema(type: 'string', description: 'The spelling that most of the books use'),
        'bookCount' => new OA\Schema(type: 'integer', minimum: 1),
        'coverUrl' => new OA\Schema(type: 'string', nullable: true, description: 'The cover of the first book'),
        'authors' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string'), description: 'Those of the first book of a series; empty for an author'),
    ],
    required: ['name', 'bookCount', 'coverUrl', 'authors'],
    component: 'BookGroupResource',
)]
final class BookGroupResource extends AbstractResource
{
    /**
     * @param BookGroup $source
     *
     * @return array{name: string, bookCount: int, coverUrl: ?string, authors: list<string>}
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'name' => $source->name,
            'bookCount' => $source->bookCount,
            'coverUrl' => $source->coverPublicId === null ? null : '/api/images/' . $source->coverPublicId . '/file',
            'authors' => $source->authors,
        ];
    }
}
