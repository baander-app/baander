<?php

declare(strict_types=1);

namespace App\Download\Interface\Resource;

use App\Download\Application\DTO\RequestedRate;
use App\Download\Domain\Model\DownloadPreset;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeInterface;
use InvalidArgumentException;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A named set of download choices a member keeps for one of their devices, to start a download from in one action. A device has at most one default preset.',
    type: 'object',
    properties: [
        'id' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'device' => new OA\Schema(description: 'The public ID of the member\'s device the preset is for', type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'name' => new OA\Schema(type: 'string'),
        'isDefault' => new OA\Schema(type: 'boolean'),
        'choices' => new OA\Schema(
            type: 'object',
            properties: [
                'resolution' => new OA\Schema(type: 'string'),
                'videoCodec' => new OA\Schema(type: 'string'),
                'rateMode' => new OA\Schema(type: 'string', enum: RequestedRate::MODES),
                'rateValue' => new OA\Schema(type: 'integer', format: 'int64'),
                'audioLanguages' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string')),
                'subtitleLanguage' => new OA\Schema(type: 'string', nullable: true),
                'burnInSubtitles' => new OA\Schema(type: 'boolean'),
                'keepHdr' => new OA\Schema(type: 'boolean'),
            ],
            required: ['resolution', 'videoCodec', 'rateMode', 'rateValue', 'audioLanguages', 'subtitleLanguage', 'burnInSubtitles', 'keepHdr'],
        ),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['id', 'device', 'name', 'isDefault', 'choices', 'createdAt', 'updatedAt'],
    component: 'DownloadPresetResource',
)]
final class DownloadPresetResource extends AbstractResource
{
    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        if (!$source instanceof DownloadPreset) {
            throw new InvalidArgumentException('A preset resource maps a download preset.');
        }
        $state = $source->getState();

        return [
            'id' => $state->publicId->toString(),
            'device' => $state->devicePublicId->toString(),
            'name' => $state->name,
            'isDefault' => $state->isDefault,
            'choices' => $state->choices->toArray(),
            'createdAt' => $state->createdAt->format(DateTimeInterface::ATOM),
            'updatedAt' => $state->updatedAt->format(DateTimeInterface::ATOM),
        ];
    }
}
