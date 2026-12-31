<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'A field left out stays as it is; one of the two is needed.',
    type: 'object',
    properties: [
        'title' => new OA\Schema(type: 'string', minLength: 1),
        'rightToLeft' => new OA\Schema(type: 'boolean', description: 'Whether the title is read from right to left'),
    ],
    component: 'RenamePublicationRequest',
)]
final readonly class RenamePublicationRequest
{
    public function __construct(
        #[Assert\NotBlank(allowNull: true, normalizer: 'mb_trim')]
        public ?string $title = null,
        public ?bool $rightToLeft = null,
    ) {
    }
}
