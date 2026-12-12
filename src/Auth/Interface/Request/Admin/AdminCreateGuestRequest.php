<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Admin;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'name' => new OA\Schema(
            type: 'string',
            minLength: 1,
            maxLength: 255,
            example: 'Alice',
            default: '',
        ),
        'expiry' => new OA\Schema(
            description: 'How long the guest account lasts before it is disabled',
            type: 'string',
            enum: ['day', 'week', 'month', 'never'],
            default: '',
        ),
        'libraries' => new OA\Schema(
            description: 'Public IDs or slugs of the libraries the guest may see',
            type: 'array',
            items: new OA\Schema(type: 'string'),
            default: [],
        ),
    ],
    required: ['name', 'expiry'],
    component: 'AdminCreateGuestRequest',
)]
final readonly class AdminCreateGuestRequest
{
    /** @param array<array-key, string> $libraries */
    public function __construct(
        #[Assert\NotBlank(message: 'Name is required.', normalizer: 'trim')]
        #[Assert\Length(min: 1, max: 255)]
        public string $name = '',

        #[Assert\NotBlank(message: 'Expiry is required.')]
        #[Assert\Choice(choices: ['day', 'week', 'month', 'never'])]
        public string $expiry = '',

        #[Assert\All([new Assert\Type('string'), new Assert\NotBlank()])]
        public array $libraries = [],
    ) {
    }
}
