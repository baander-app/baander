<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use App\Catalog\Domain\ValueObject\VideoName\ExtraKind;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'width' => new OA\Schema(type: 'integer', nullable: true),
        'height' => new OA\Schema(type: 'integer', nullable: true),
        'duration' => new OA\Schema(type: 'number', nullable: true),
        'videoBitrate' => new OA\Schema(type: 'integer', nullable: true),
        'positionSeconds' => new OA\Schema(type: 'number', nullable: true),
        'lastPlayedAt' => new OA\Schema(type: 'string', nullable: true, format: 'date-time'),
        'placementPublicId' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'videoPublicId' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'kind' => new OA\Schema(type: 'string', enum: [ExtraKind::class]),
        'disc' => new OA\Schema(
            description: 'The disc title the extra plays; null for a media file. The disc\'s menu opens with the extra\'s `videoPublicId`.',
            type: 'object',
            nullable: true,
            properties: [
                'name' => new OA\Schema(
                    description: 'The disc backup\'s name: an ISO image\'s file name without its extension, or the folder that holds its VIDEO_TS or BDMV folder.',
                    type: 'string',
                ),
                'format' => new OA\Schema(description: 'The disc standard.', type: 'string', enum: ['dvd', 'bluray']),
                'title' => new OA\Schema(description: 'The DVD title or Blu-ray playlist number.', type: 'integer', minimum: 0),
            ],
            required: ['name', 'format', 'title'],
        ),
    ],
    required: ['publicId', 'width', 'height', 'duration', 'videoBitrate', 'positionSeconds', 'lastPlayedAt', 'placementPublicId', 'videoPublicId', 'kind', 'disc'],
    component: 'VideoExtraResource',
)]
final class VideoExtraResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return array_intersect_key($source, array_flip(['publicId', 'width', 'height', 'duration', 'videoBitrate', 'positionSeconds', 'lastPlayedAt', 'placementPublicId', 'videoPublicId', 'kind', 'disc']));
    }
}
