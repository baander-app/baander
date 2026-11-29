<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(type: 'object', properties: [
    'expectedVersion' => new OA\Schema(type: 'integer', minimum: 0),
], required: ['expectedVersion'], component: 'ResetSeriesSubtitlePreferenceRequest')]
final readonly class ResetSeriesSubtitlePreferenceRequest
{
    public function __construct(#[Assert\PositiveOrZero] public int $expectedVersion)
    {
    }
}
