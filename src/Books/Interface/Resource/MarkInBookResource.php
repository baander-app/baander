<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\MarkInBook;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    allOf: [
        new OA\Schema(ref: BookMarkResource::class),
        new OA\Schema(type: 'object', properties: ['book' => new OA\Schema(ref: BookResource::class)], required: ['book']),
    ],
    component: 'MarkInBookResource',
)]
final class MarkInBookResource extends AbstractResource
{
    /**
     * @param MarkInBook $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [...BookMarkResource::from($source->mark), 'book' => BookResource::from($source->book)];
    }
}
