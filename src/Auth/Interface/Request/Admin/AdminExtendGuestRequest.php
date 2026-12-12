<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Admin;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'expiry' => new OA\Schema(
            description: 'How much longer the guest account lasts, counted from the later of now and its current expiry; `never` removes the expiry',
            type: 'string',
            enum: ['day', 'week', 'month', 'never'],
            default: '',
        ),
    ],
    required: ['expiry'],
    component: 'AdminExtendGuestRequest',
)]
final readonly class AdminExtendGuestRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Expiry is required.')]
        #[Assert\Choice(choices: ['day', 'week', 'month', 'never'])]
        public string $expiry = '',
    ) {
    }
}
