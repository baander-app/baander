<?php

declare(strict_types=1);

namespace App\Download\Interface\Request;

use App\Download\Application\Service\DownloadPresets;
use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    description: 'What changes; a field left out stays as it is',
    type: 'object',
    properties: [
        'name' => new OA\Schema(description: 'Unique among the device\'s presets', type: 'string', maxLength: DownloadPresets::NAME_LENGTH, minLength: 1),
        'isDefault' => new OA\Schema(description: 'Whether the preset is the device\'s default; marking it unmarks the default before it', type: 'boolean'),
    ],
    component: 'DownloadPresetUpdateRequest',
)]
final readonly class DownloadPresetUpdateRequest
{
    public function __construct(
        #[Assert\NotBlank(allowNull: true, normalizer: 'trim')]
        #[Assert\Length(max: DownloadPresets::NAME_LENGTH, normalizer: 'trim')]
        public ?string $name = null,
        public ?bool $isDefault = null,
    ) {
    }
}
