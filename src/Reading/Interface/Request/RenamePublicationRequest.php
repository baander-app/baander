<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: ['title' => new OA\Schema(type: 'string', minLength: 1)],
    required: ['title'],
    component: 'RenamePublicationRequest',
)]
final readonly class RenamePublicationRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $title,
    ) {
    }
}
