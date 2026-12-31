<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Domain\ValueObject\Place;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A place in a book: it stands before a character',
    type: 'object',
    properties: [
        'section' => new OA\Schema(type: 'integer', minimum: 1, description: 'The number of the section'),
        'character' => new OA\Schema(type: 'integer', minimum: 0, description: 'Counted from 0 in the section'),
    ],
    required: ['section', 'character'],
    component: 'BookPlaceResource',
)]
final class BookPlaceResource extends AbstractResource
{
    /**
     * @param Place $source
     *
     * @return array{section: int, character: int}
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return ['section' => $source->section, 'character' => $source->character];
    }
}
