<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use App\Shared\Interface\Validator\EqSettings;
use App\Shared\Interface\Validator\EqSettingsSchema;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'payload' => new EqSettingsSchema(allowLegacy: true),
        'version' => new OA\Schema(
            type: 'integer',
            minimum: 0,
            example: 0,
        ),
    ],
    required: ['payload', 'version'],
    component: 'SaveAudioPreferencesRequest',
)]
final readonly class SaveAudioPreferencesRequest
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        #[Assert\NotNull(message: 'Payload is required.')]
        #[Assert\Type(type: 'array', message: 'Payload must be an object.')]
        #[EqSettings]
        public array $payload = [],
        #[Assert\NotNull(message: 'Version is required.')]
        #[Assert\GreaterThanOrEqual(value: 0, message: 'Version must be at least 0.')]
        public int $version = 0,
    ) {}
}
