<?php

declare(strict_types=1);

namespace App\Auth\Interface\Resource\OAuth;

use App\Auth\Domain\Model\OAuth\SignedInDevice;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'chainId' => new OA\Schema(
            description: 'The refresh chain identifier',
            type: 'string',
            format: 'uuid',
        ),
        'clientName' => new OA\Schema(
            description: 'The OAuth client the device signed in with',
            type: 'string',
        ),
        'deviceName' => new OA\Schema(
            description: 'The device name the client sent, or the client name when it sent none',
            type: 'string',
        ),
        'lastUsedAt' => new OA\Schema(
            description: 'When the chain was most recently issued or refreshed',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
    ],
    required: ['chainId', 'clientName', 'deviceName', 'lastUsedAt'],
    component: 'SignedInDeviceResource',
)]
final class SignedInDeviceResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof SignedInDevice);

        return [
            'chainId' => $source->getChainId()->toString(),
            'clientName' => $source->getClientName(),
            'deviceName' => $source->getDeviceName(),
            'lastUsedAt' => $source->getLastUsedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}
