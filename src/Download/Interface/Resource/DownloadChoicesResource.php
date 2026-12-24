<?php

declare(strict_types=1);

namespace App\Download\Interface\Resource;

use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\RequestedRate;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\RequestedQuality;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'Every choice a download of the video to the device offers. An option with `available` false names why in `reason`: `above_source` (larger than the source, or HDR from an SDR source), `server_cannot_encode` (no download encoder the media workers qualified covers it, H.264 is never HDR, or the disc title jumps between its parts), `device_cannot_decode`, `quality_policy`, `user_cap`, `disc_title` (a disc title is only converted), `dolby_vision_profile` (a Dolby Vision profile 5 source: as its Original only for a device that decodes profile 5, and converted only where a media worker has a libplacebo device), `duration_unknown` (the average bitrate mode of a source whose length is unknown), `downloads_disabled` (the member may not download) or `no_download_slots` (the server prepares no downloads, so only the Original is offered). A selection of available options is still refused as `rate_too_low` when its audio tracks alone take its bitrate or its size.',
    type: 'object',
    properties: [
        'video' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'original' => new OA\Schema(
            description: 'The source file downloaded byte for byte, with every track it holds',
            type: 'object',
            properties: [
                'available' => new OA\Schema(type: 'boolean'),
                'reason' => new OA\Schema(type: 'string', enum: DownloadChoicesResource::REASONS, nullable: true),
            ],
            required: ['available', 'reason'],
        ),
        'resolutions' => new OA\Schema(
            description: 'The source\'s own size as `source`, then every ladder tier, smallest first; a tier is the bounding box of the converted frame, which keeps the source\'s aspect',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'id' => new OA\Schema(type: 'string', enum: RequestedQuality::CHOICES),
                    'width' => new OA\Schema(type: 'integer'),
                    'height' => new OA\Schema(type: 'integer'),
                    'available' => new OA\Schema(type: 'boolean'),
                    'reason' => new OA\Schema(type: 'string', enum: DownloadChoicesResource::REASONS, nullable: true),
                ],
                required: ['id', 'width', 'height', 'available', 'reason'],
            ),
        ),
        'codecs' => new OA\Schema(
            description: 'Each video codec of a converted download: in SDR with its rate modes, and with the source\'s HDR kept at 10 bits; VVC is Main 10 at 10 bits even in SDR',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'codec' => new OA\Schema(type: 'string', enum: DownloadEncoder::CODECS),
                    'available' => new OA\Schema(type: 'boolean'),
                    'reason' => new OA\Schema(type: 'string', enum: DownloadChoicesResource::REASONS, nullable: true),
                    'rateModes' => new OA\Schema(
                        type: 'array',
                        items: new OA\Schema(
                            type: 'object',
                            properties: [
                                'mode' => new OA\Schema(type: 'string', enum: RequestedRate::MODES),
                                'available' => new OA\Schema(type: 'boolean'),
                                'reason' => new OA\Schema(type: 'string', enum: DownloadChoicesResource::REASONS, nullable: true),
                            ],
                            required: ['mode', 'available', 'reason'],
                        ),
                    ),
                    'hdr' => new OA\Schema(
                        type: 'object',
                        properties: [
                            'available' => new OA\Schema(type: 'boolean'),
                            'reason' => new OA\Schema(type: 'string', enum: DownloadChoicesResource::REASONS, nullable: true),
                            'rateModes' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(
                                    type: 'object',
                                    properties: [
                                        'mode' => new OA\Schema(type: 'string', enum: RequestedRate::MODES),
                                        'available' => new OA\Schema(type: 'boolean'),
                                        'reason' => new OA\Schema(type: 'string', enum: DownloadChoicesResource::REASONS, nullable: true),
                                    ],
                                    required: ['mode', 'available', 'reason'],
                                ),
                            ),
                        ],
                        required: ['available', 'reason', 'rateModes'],
                    ),
                ],
                required: ['codec', 'available', 'reason', 'rateModes', 'hdr'],
            ),
        ),
        'audioTracks' => new OA\Schema(
            description: 'What a converted download does with each audio track: copies one the device plays and MP4 carries, and converts any other to AAC',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'streamIndex' => new OA\Schema(type: 'integer'),
                    'codec' => new OA\Schema(type: 'string', nullable: true),
                    'channels' => new OA\Schema(type: 'integer', nullable: true),
                    'language' => new OA\Schema(type: 'string', nullable: true),
                    'title' => new OA\Schema(type: 'string', nullable: true),
                    'default' => new OA\Schema(type: 'boolean'),
                    'action' => new OA\Schema(type: 'string', enum: ['copy', 'convert']),
                ],
                required: ['streamIndex', 'codec', 'channels', 'language', 'title', 'default', 'action'],
            ),
        ),
        'subtitleTracks' => new OA\Schema(
            description: 'How a converted download can carry each subtitle track: a text track as a soft track or burned in, an image track only burned in (`reason` `image_subtitle`)',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'key' => new OA\Schema(type: 'string'),
                    'codec' => new OA\Schema(type: 'string'),
                    'language' => new OA\Schema(type: 'string'),
                    'title' => new OA\Schema(type: 'string'),
                    'default' => new OA\Schema(type: 'boolean'),
                    'forced' => new OA\Schema(type: 'boolean'),
                    'sdh' => new OA\Schema(type: 'boolean'),
                    'delivery' => new OA\Schema(type: 'string', enum: ['soft', 'burn_in']),
                    'reason' => new OA\Schema(type: 'string', enum: ['image_subtitle'], nullable: true),
                ],
                required: ['key', 'codec', 'language', 'title', 'default', 'forced', 'sdh', 'delivery', 'reason'],
            ),
        ),
    ],
    required: ['video', 'original', 'resolutions', 'codecs', 'audioTracks', 'subtitleTracks'],
    component: 'DownloadChoicesResource',
)]
final class DownloadChoicesResource extends AbstractResource
{
    /** The reasons an option of the choices answer can carry. */
    public const array REASONS = [
        'above_source',
        'server_cannot_encode',
        'device_cannot_decode',
        'quality_policy',
        'user_cap',
        'disc_title',
        'dolby_vision_profile',
        'duration_unknown',
        'downloads_disabled',
        'no_download_slots',
    ];

    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        assert($source instanceof DownloadChoiceList);

        return [
            'video' => $source->video->toString(),
            'original' => self::option($source->original),
            'resolutions' => array_map(static fn (array $resolution): array => [
                'id' => $resolution['id'],
                'width' => $resolution['width'],
                'height' => $resolution['height'],
                ...self::option($resolution['reason']),
            ], $source->resolutions),
            'codecs' => array_map(static fn (array $codec): array => [
                'codec' => $codec['codec'],
                ...self::option($codec['reason']),
                'rateModes' => self::rateModes($codec['rateModes']),
                'hdr' => [
                    ...self::option($codec['hdr']['reason']),
                    'rateModes' => self::rateModes($codec['hdr']['rateModes']),
                ],
            ], $source->codecs),
            'audioTracks' => $source->audioTracks,
            'subtitleTracks' => array_map(static fn (array $track): array => [
                ...$track,
                'reason' => $track['reason']?->value,
            ], $source->subtitleTracks),
        ];
    }

    /** @return array{available: bool, reason: ?string} */
    private static function option(?DownloadChoiceReason $reason): array
    {
        return ['available' => $reason === null, 'reason' => $reason?->value];
    }

    /**
     * @param array<string, ?DownloadChoiceReason> $modes
     * @return list<array{mode: string, available: bool, reason: ?string}>
     */
    private static function rateModes(array $modes): array
    {
        return array_map(
            static fn (string $mode, ?DownloadChoiceReason $reason): array => ['mode' => $mode, ...self::option($reason)],
            array_keys($modes),
            array_values($modes),
        );
    }
}
