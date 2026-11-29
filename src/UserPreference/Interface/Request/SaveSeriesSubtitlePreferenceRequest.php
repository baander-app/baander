<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(type: 'object', properties: [
    'expectedVersion' => new OA\Schema(type: 'integer', minimum: 0),
    'trackKey' => new OA\Schema(type: 'string', nullable: true, description: 'Current inventory key, or null to remember Off.'),
], required: ['expectedVersion', 'trackKey'], component: 'SaveSeriesSubtitlePreferenceRequest')]
final readonly class SaveSeriesSubtitlePreferenceRequest
{
    public function __construct(
        #[Assert\PositiveOrZero]
        public int $expectedVersion,
        #[Assert\Length(max: 255)]
        public ?string $trackKey,
    ) {
    }
}
