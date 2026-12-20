<?php

declare(strict_types=1);

namespace App\Session\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'companionId' => new OA\Schema(type: 'string', format: 'uuid'),
    ],
    required: ['companionId'],
    component: 'CompanionChannelRequest',
)]
final readonly class CompanionChannelRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $companionId,
    ) {}
}
