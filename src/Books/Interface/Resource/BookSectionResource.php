<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Domain\ValueObject\Section;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A document of a book. Its number is its place in the list, from 1, and its prepared file is called so, such as `3.xhtml`',
    type: 'object',
    properties: [
        'length' => new OA\Schema(type: 'integer', minimum: 0, description: 'How many characters it has, counted as places are'),
        'linear' => new OA\Schema(type: 'boolean', description: 'False for a document that is reached by a link alone; reading passes it over'),
        'size' => new OA\Schema(
            type: 'array',
            nullable: true,
            minItems: 2,
            maxItems: 2,
            items: new OA\Schema(type: 'number'),
            description: 'Width and height in CSS pixels of a page with a fixed layout; null for flowing text',
        ),
        'side' => new OA\Schema(type: 'string', nullable: true, enum: ['left', 'right', 'center'], description: 'Where a page with a fixed layout stands in its pair'),
    ],
    required: ['length', 'linear', 'size', 'side'],
    component: 'BookSectionResource',
)]
final class BookSectionResource extends AbstractResource
{
    /**
     * @param Section $source
     *
     * @return array{length: int, linear: bool, size: array{float, float}|null, side: ?string}
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'length' => $source->length,
            'linear' => $source->isLinear,
            'size' => $source->fixedSize,
            'side' => $source->side,
        ];
    }
}
