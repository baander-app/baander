<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use App\UserPreference\Application\Settings\AccountPreferenceDefinitions;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'mood' => new OA\Schema(
            type: 'string',
            maxLength: 32,
            enum: AccountPreferenceDefinitions::THEME_MOODS,
            example: 'dark',
        ),
    ],
    required: ['mood'],
    component: 'UpdateThemeMoodRequest',
)]
final readonly class UpdateThemeMoodRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Mood is required.')]
        #[Assert\Choice(choices: AccountPreferenceDefinitions::THEME_MOODS, message: 'Invalid mood. Choose from: dark, warm, cool, balanced.')]
        #[Assert\Length(max: 32)]
        public string $mood = '',
    ) {
    }
}
