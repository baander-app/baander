<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(type: 'object', properties: [
    'expectedVersion' => new OA\Schema(type: 'integer', minimum: 0),
    'trackKey' => new OA\Schema(type: 'string', description: 'Current audio inventory key.'),
], required: ['expectedVersion', 'trackKey'], component: 'SaveSeriesAudioPreferenceRequest')]
final readonly class SaveSeriesAudioPreferenceRequest
{
    public function __construct(
        #[Assert\PositiveOrZero]
        public int $expectedVersion,
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $trackKey,
    ) {
    }
}
