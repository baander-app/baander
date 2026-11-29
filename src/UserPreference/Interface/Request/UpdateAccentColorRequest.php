<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use App\UserPreference\Application\Settings\AccountPreferenceDefinitions;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'color' => new OA\Schema(
            type: 'string',
            maxLength: AccountPreferenceDefinitions::ACCENT_COLOR_MAX_LENGTH,
            example: 'violet',
            default: '',
        ),
    ],
    required: ['color'],
    component: 'UpdateAccentColorRequest',
)]
final readonly class UpdateAccentColorRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Color is required.')]
        #[Assert\Length(max: AccountPreferenceDefinitions::ACCENT_COLOR_MAX_LENGTH)]
        public string $color = '',
    ) {
    }
}
