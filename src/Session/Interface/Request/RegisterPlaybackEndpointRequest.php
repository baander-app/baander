<?php

declare(strict_types=1);

namespace App\Session\Interface\Request;

use App\Session\Application\DTO\PlaybackDestinationKind;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'deviceId' => new OA\Schema(type: 'string'),
        'endpointId' => new OA\Schema(type: 'string'),
        'name' => new OA\Schema(
            type: 'string',
            minLength: 1,
            maxLength: 128,
            default: 'Browser',
        ),
        'kind' => new OA\Schema(
            type: 'string',
            enum: ['browser', 'tv', 'mobile', 'dlna', 'cast'],
            default: 'browser',
        ),
        'capabilities' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                enum: ['song', 'video', 'volume', 'subtitle-rendering'],
            ),
            minItems: 1,
            maxItems: 4,
            default: ['song', 'video'],
        ),
        'tabId' => new OA\Schema(
            type: 'string',
            nullable: true,
            default: null,
        ),
        'localRecoveryEligible' => new OA\Schema(type: 'boolean', default: false),
        'pageId' => new OA\Schema(
            type: 'string',
            nullable: true,
            default: null,
        ),
    ],
    required: ['deviceId', 'endpointId'],
    component: 'RegisterPlaybackEndpointRequest',
)]
final readonly class RegisterPlaybackEndpointRequest
{
    /** @param list<string> $capabilities */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $deviceId,
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $endpointId,
        #[Assert\NotBlank]
        #[Assert\Length(min: 1, max: 128)]
        public string $name = 'Browser',
        #[Assert\Count(min: 1, max: 4)]
        #[Assert\All(constraints: [new Assert\Choice(choices: ['song', 'video', 'volume', 'subtitle-rendering'])])]
        public array $capabilities = ['song', 'video'],
        #[Assert\Uuid]
        public ?string $tabId = null,
        public bool $localRecoveryEligible = false,
        #[Assert\Uuid]
        public ?string $pageId = null,
        #[Assert\Choice(choices: PlaybackDestinationKind::VALUES)]
        public string $kind = 'browser',
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
