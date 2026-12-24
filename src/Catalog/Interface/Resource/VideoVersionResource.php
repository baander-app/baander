<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;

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
        'source' => new OA\Schema(
            description: 'What the version plays from: a media file, or one title of a DVD-Video or Blu-ray backup.',
            type: 'object',
            properties: [
                'kind' => new OA\Schema(type: 'string', enum: ['file', 'disc']),
                'format' => new OA\Schema(
                    description: 'The disc standard; null for a file.',
                    type: 'string',
                    nullable: true,
                    enum: ['dvd', 'bluray'],
                ),
                'name' => new OA\Schema(
                    description: 'The disc backup\'s name, the same as on the disc of an extra from that backup; null for a file.',
                    type: 'string',
                    nullable: true,
                ),
                'menu' => new OA\Schema(
                    description: 'Whether the disc\'s authored menu can be opened: true for a DVD or Blu-ray backup on a server that encodes video; false for a file and on a server that encodes no video.',
                    type: 'boolean',
                ),
                'playable' => new OA\Schema(
                    description: 'Whether this server can play the version. A disc title plays encoded, or a Blu-ray title as a copy whose audio the server converts, so a server that encodes no video cannot play it; whether a file or disc title suits the viewer\'s device is decided when playback starts.',
                    type: 'boolean',
                ),
                'unavailableReason' => new OA\Schema(
                    description: 'Why the server cannot play the version, in the reason vocabulary of a playback delivery; null when it can.',
                    type: 'string',
                    nullable: true,
                    enum: ['disc_title_requires_encoding'],
                ),
            ],
            required: ['kind', 'format', 'name', 'menu', 'playable', 'unavailableReason'],
        ),
    ],
    required: ['publicId', 'width', 'height', 'duration', 'videoBitrate', 'positionSeconds', 'lastPlayedAt', 'source'],
    component: 'VideoVersionResource',
)]
final class VideoVersionResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return array_intersect_key($source, array_flip(['publicId', 'width', 'height', 'duration', 'videoBitrate', 'positionSeconds', 'lastPlayedAt', 'source']));
    }
}
