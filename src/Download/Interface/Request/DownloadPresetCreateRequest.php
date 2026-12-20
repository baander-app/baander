<?php

declare(strict_types=1);

namespace App\Download\Interface\Request;

use App\Download\Application\Service\DownloadPresets;
use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    type: 'object',
    properties: [
        'name' => new OA\Schema(description: 'Unique among the device\'s presets', type: 'string', maxLength: DownloadPresets::NAME_LENGTH, minLength: 1),
        'isDefault' => new OA\Schema(description: 'Whether the preset becomes the device\'s default, which unmarks the default before it', type: 'boolean', default: false),
        'choices' => new OA\Schema(ref: DownloadPresetChoicesRequest::class),
    ],
    required: ['name', 'choices'],
    component: 'DownloadPresetCreateRequest',
)]
final readonly class DownloadPresetCreateRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: DownloadPresets::NAME_LENGTH, normalizer: 'trim')]
        public string $name,
        #[Assert\Valid]
        public DownloadPresetChoicesRequest $choices,
        public bool $isDefault = false,
    ) {
    }
}
