<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use App\UserPreference\Application\UserPreferenceLimits;
use App\Shared\Interface\Validator\EqSettings;
use App\Shared\Interface\Validator\EqSettingsSchema;
use App\Shared\Interface\Validator\JsonEncodedSize;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(
    type: 'object',
    properties: [
        'name' => new OA\Schema(
            type: 'string',
            maxLength: 255,
            example: 'Headphones',
            default: '',
        ),
        'icon' => new OA\Schema(
            type: 'string',
            enum: ['headphones', 'speakers', 'hifi-speaker', 'wireless-speaker', 'car', 'tv', 'monitor', 'custom'],
            example: 'headphones',
            default: 'custom',
        ),
        'payload' => new OA\Schema(
            description: 'Complete versioned EQ settings; at most 16,384 compact JSON bytes. Omit to preserve the existing partial-write behavior.',
            nullable: true,
            allOf: [new EqSettingsSchema()],
        ),
        'archivedLegacyPayload' => new OA\Schema(
            description: 'Explicitly archive a historical unversioned profile object or empty array. Mutually exclusive with payload and recoveryKey; schemaVersion is forbidden.',
            nullable: true,
            anyOf: [
                new OA\Schema(type: 'object', not: new OA\Schema(required: ['schemaVersion'])),
                new OA\Schema(type: 'array', items: new OA\Schema(), maxItems: 0),
            ],
        ),
        'recoveryKey' => new OA\Schema(type: 'string', format: 'uuid', nullable: true),
        'deviceId' => new OA\Schema(
            description: 'Client audio-output token, independent of database identity',
            type: 'string',
            nullable: true,
            maxLength: UserPreferenceLimits::EQ_DEVICE_ID_LENGTH,
            example: 'audio-output-group-abc',
            default: null,
        ),
    ],
    required: ['name', 'icon'],
    component: 'CreateEqDeviceProfileRequest',
)]
final readonly class CreateEqDeviceProfileRequest
{
    /**
     * @param array<array-key, mixed>|null $payload
     * @param array<array-key, mixed>|null $archivedLegacyPayload
     */
    public function __construct(
        #[Assert\NotBlank(message: 'Name is required.')]
        #[Assert\Length(max: 255, maxMessage: 'Name must be at most 255 characters.')]
        public string $name = '',
        #[Assert\NotBlank(message: 'Icon is required.')]
        #[Assert\Choice(choices: ['headphones', 'speakers', 'hifi-speaker', 'wireless-speaker', 'car', 'tv', 'monitor', 'custom'], message: 'Invalid icon.')]
        public string $icon = 'custom',
        #[Assert\Length(max: UserPreferenceLimits::EQ_DEVICE_ID_LENGTH)]
        public ?string $deviceId = null,
        #[EqSettings(allowLegacy: false)]
        #[JsonEncodedSize(max: UserPreferenceLimits::EQ_PAYLOAD_BYTES)]
        public ?array $payload = null,
        #[Assert\Uuid]
        public ?string $recoveryKey = null,

        #[JsonEncodedSize(max: UserPreferenceLimits::EQ_PAYLOAD_BYTES)]
        public ?array $archivedLegacyPayload = null,
    ) {}
    #[Assert\Callback]
    public function validateArchive(ExecutionContextInterface $context): void
    {
        if ($this->archivedLegacyPayload === null) {
            return;
        }
        if ($this->payload !== null || $this->recoveryKey !== null) {
            $context->buildViolation('Archived settings cannot be combined with payload or recoveryKey.')
                ->atPath('archivedLegacyPayload')->addViolation();
        }
        if (array_key_exists('schemaVersion', $this->archivedLegacyPayload)
            || ($this->archivedLegacyPayload !== [] && array_is_list($this->archivedLegacyPayload))) {
            $context->buildViolation('Archived settings must be an unversioned historical object or empty array.')
                ->atPath('archivedLegacyPayload')->addViolation();
        }
    }

}
