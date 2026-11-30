<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'name' => new OA\Schema(
            type: 'string',
            minLength: 1,
            maxLength: 255
        )
    ],
    required: [
        'name'
    ],
    component: 'PersonalMovieCollectionNameRequest'
)]
final readonly class PersonalMovieCollectionNameRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name,
    ) {
    }
}
