<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use App\Shared\Interface\Validator\JsonEncodedSize;
use App\Shared\Interface\Validator\EqSettings;
use App\Shared\Interface\Validator\EqSettingsSchema;
use App\UserPreference\Application\UserPreferenceLimits;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(
    type: 'object',
    properties: [
        'name' => new OA\Schema(
            type: 'string',
            nullable: true,
            maxLength: 255,
            example: 'Living Room',
            default: null,
        ),
        'icon' => new OA\Schema(
            type: 'string',
            nullable: true,
            enum: ['headphones', 'speakers', 'hifi-speaker', 'wireless-speaker', 'car', 'tv', 'monitor', 'custom'],
            example: 'speakers',
            default: null,
        ),
        'deviceId' => new OA\Schema(
            description: 'Client audio-output token, independent of database identity',
            type: 'string',
            nullable: true,
            maxLength: UserPreferenceLimits::EQ_DEVICE_ID_LENGTH,
            default: null,
        ),
        'payload' => new OA\Schema(
            description: 'Complete versioned settings or an existing unversioned legacy payload; at most 16,384 compact JSON bytes.',
            nullable: true,
            anyOf: [
                new EqSettingsSchema(),
                new OA\Schema(type: 'object', not: new OA\Schema(required: ['schemaVersion'])),
                new OA\Schema(type: 'array', items: new OA\Schema()),
            ],
        ),
        'baselineRevision' => new OA\Schema(type: 'integer', nullable: true, minimum: 1),
        'sortOrder' => new OA\Schema(
            type: 'integer',
            nullable: true,
            example: 0,
            default: null,
        ),
    ],
    component: 'UpdateEqDeviceProfileRequest',
)]
final readonly class UpdateEqDeviceProfileRequest
{
    /** @param array<array-key, mixed>|null $payload */
    public function __construct(
        #[Assert\Length(max: 255, maxMessage: 'Name must be at most 255 characters.')]
        public ?string $name = null,
        #[Assert\Choice(choices: ['headphones', 'speakers', 'hifi-speaker', 'wireless-speaker', 'car', 'tv', 'monitor', 'custom'], message: 'Invalid icon.')]
        public ?string $icon = null,
        #[Assert\Length(max: UserPreferenceLimits::EQ_DEVICE_ID_LENGTH)]
        public ?string $deviceId = null,
        #[Assert\Type(type: 'array', message: 'Payload must be an object.')]
        #[JsonEncodedSize(max: UserPreferenceLimits::EQ_PAYLOAD_BYTES)]
        public ?array $payload = null,
        #[Assert\Type(type: 'integer', message: 'Sort order must be an integer.')]
        public ?int $sortOrder = null,
        #[Assert\Positive]
        public ?int $baselineRevision = null,
    ) {}
    #[Assert\Callback]
    public function validateVersionedPayload(ExecutionContextInterface $context): void
    {
        if ($this->payload !== null && array_key_exists('schemaVersion', $this->payload)) {
            $context->getValidator()->inContext($context)->atPath('payload')->validate($this->payload, new EqSettings(allowLegacy: false));
        }
    }

}
