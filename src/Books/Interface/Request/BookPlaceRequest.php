<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'A place in a book: it stands before a character',
    type: 'object',
    properties: [
        'section' => new OA\Schema(type: 'integer', minimum: 1, description: 'The number of the section'),
        'character' => new OA\Schema(type: 'integer', minimum: 0, description: 'Counted from 0 in the section'),
    ],
    required: ['section', 'character'],
    component: 'BookPlaceRequest',
)]
final readonly class BookPlaceRequest
{
    public function __construct(
        #[Assert\Positive]
        public int $section,
        #[Assert\PositiveOrZero]
        public int $character,
    ) {
    }
}
