<?php

declare(strict_types=1);

namespace App\Session\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'code' => new OA\Schema(type: 'string', example: 'A1B2-C3D4'),
        'name' => new OA\Schema(type: 'string', minLength: 1, maxLength: 128),
    ],
    required: ['code', 'name'],
    component: 'RegisterCompanionRequest',
)]
final readonly class RegisterCompanionRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 8, max: 16)]
        public string $code,
        #[Assert\NotBlank]
        #[Assert\Length(min: 1, max: 128)]
        public string $name,
    ) {}
}
