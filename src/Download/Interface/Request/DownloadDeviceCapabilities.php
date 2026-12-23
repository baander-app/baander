<?php

declare(strict_types=1);

namespace App\Download\Interface\Request;

use App\Download\Application\DTO\DownloadDevice;
use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What the device that will play a download decodes and shows. Every request carries it: a download
 * keeps its request's declaration for a later retry, the server keeps none for the device, and live
 * playback negotiation does not read it.
 */
#[Exclude]
#[OA\Schema(
    type: 'object',
    properties: [
        'containers' => new OA\Schema(
            description: 'The containers the device plays a file in, as Media delivery names them, such as `mp4` or `matroska`',
            type: 'array',
            items: new OA\Schema(type: 'string', maxLength: DownloadDeviceCapabilities::NAME_LENGTH),
            minItems: 1,
            maxItems: DownloadDeviceCapabilities::LIST_LENGTH,
        ),
        'videoCodecs' => new OA\Schema(
            description: 'The video codecs the device decodes, such as `h264`, `hevc`, `av1` and `vvc`; a 10-bit-only codec such as VVC also needs `tenBitVideoCodecs`',
            type: 'array',
            items: new OA\Schema(type: 'string', maxLength: DownloadDeviceCapabilities::NAME_LENGTH),
            maxItems: DownloadDeviceCapabilities::LIST_LENGTH,
            default: [],
        ),
        'audioCodecs' => new OA\Schema(
            description: 'The audio codecs the device decodes, such as `aac`, `ac3` and `eac3`',
            type: 'array',
            items: new OA\Schema(type: 'string', maxLength: DownloadDeviceCapabilities::NAME_LENGTH),
            maxItems: DownloadDeviceCapabilities::LIST_LENGTH,
            default: [],
        ),
        'maxWidth' => new OA\Schema(type: 'integer', nullable: true, minimum: 0, exclusiveMinimum: true, default: null),
        'maxHeight' => new OA\Schema(type: 'integer', nullable: true, minimum: 0, exclusiveMinimum: true, default: null),
        'maxAudioChannels' => new OA\Schema(type: 'integer', nullable: true, minimum: 0, exclusiveMinimum: true, default: null),
        'maxBitDepth' => new OA\Schema(type: 'integer', minimum: 8, maximum: 16, default: 8),
        'pixelFormats' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(type: 'string', maxLength: DownloadDeviceCapabilities::NAME_LENGTH),
            maxItems: DownloadDeviceCapabilities::LIST_LENGTH,
            default: ['yuv420p', 'yuvj420p', 'nv12'],
        ),
        'tenBitVideoCodecs' => new OA\Schema(
            description: 'The video codecs the device decodes at 10 bits, including VVC for SDR as well as HDR downloads',
            type: 'array',
            items: new OA\Schema(type: 'string', maxLength: DownloadDeviceCapabilities::NAME_LENGTH),
            maxItems: DownloadDeviceCapabilities::LIST_LENGTH,
            default: [],
        ),
        'pqVideoCodecs' => new OA\Schema(
            description: 'The video codecs the device decodes at 10 bits with the PQ transfer function (HDR10)',
            type: 'array',
            items: new OA\Schema(type: 'string', maxLength: DownloadDeviceCapabilities::NAME_LENGTH),
            maxItems: DownloadDeviceCapabilities::LIST_LENGTH,
            default: [],
        ),
        'hlgVideoCodecs' => new OA\Schema(
            description: 'The video codecs the device decodes at 10 bits with the HLG transfer function',
            type: 'array',
            items: new OA\Schema(type: 'string', maxLength: DownloadDeviceCapabilities::NAME_LENGTH),
            maxItems: DownloadDeviceCapabilities::LIST_LENGTH,
            default: [],
        ),
        'dolbyVisionProfiles' => new OA\Schema(
            description: 'The Dolby Vision profiles the device decodes',
            type: 'array',
            items: new OA\Schema(type: 'integer', minimum: 0, maximum: DownloadDeviceCapabilities::DOLBY_VISION_PROFILE_MAX),
            maxItems: DownloadDeviceCapabilities::LIST_LENGTH,
            default: [],
        ),
        'hdrDisplay' => new OA\Schema(description: 'Whether the device\'s display shows HDR', type: 'boolean', default: false),
        'screenClass' => new OA\Schema(
            description: 'The kind of screen the download is watched on, which chooses the perceptual model of a quality estimate',
            type: 'string',
            enum: DownloadDeviceCapabilities::SCREEN_CLASSES,
        ),
    ],
    required: ['containers', 'screenClass'],
    component: 'DownloadDeviceCapabilities',
)]
final readonly class DownloadDeviceCapabilities
{
    public const int NAME_LENGTH = 32;

    public const int LIST_LENGTH = 32;

    public const int DOLBY_VISION_PROFILE_MAX = 20;

    public const array SCREEN_CLASSES = ['phone', 'tablet', 'laptop', 'desktop', 'tv_1080p', 'tv_2160p'];

    /**
     * @param list<string> $containers
     * @param list<string> $videoCodecs
     * @param list<string> $audioCodecs
     * @param list<string> $pixelFormats
     * @param list<string> $tenBitVideoCodecs
     * @param list<string> $pqVideoCodecs
     * @param list<string> $hlgVideoCodecs
     * @param list<int> $dolbyVisionProfiles
     */
    public function __construct(
        #[Assert\Count(min: 1, max: self::LIST_LENGTH)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::NAME_LENGTH)])]
        public array $containers,
        #[Assert\Choice(choices: self::SCREEN_CLASSES)]
        public string $screenClass,
        #[Assert\Count(max: self::LIST_LENGTH)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::NAME_LENGTH)])]
        public array $videoCodecs = [],
        #[Assert\Count(max: self::LIST_LENGTH)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::NAME_LENGTH)])]
        public array $audioCodecs = [],
        #[Assert\Positive]
        public ?int $maxWidth = null,
        #[Assert\Positive]
        public ?int $maxHeight = null,
        #[Assert\Positive]
        public ?int $maxAudioChannels = null,
        #[Assert\Range(min: 8, max: 16)]
        public int $maxBitDepth = 8,
        #[Assert\Count(max: self::LIST_LENGTH)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::NAME_LENGTH)])]
        public array $pixelFormats = ['yuv420p', 'yuvj420p', 'nv12'],
        #[Assert\Count(max: self::LIST_LENGTH)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::NAME_LENGTH)])]
        public array $tenBitVideoCodecs = [],
        #[Assert\Count(max: self::LIST_LENGTH)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::NAME_LENGTH)])]
        public array $pqVideoCodecs = [],
        #[Assert\Count(max: self::LIST_LENGTH)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::NAME_LENGTH)])]
        public array $hlgVideoCodecs = [],
        #[Assert\Count(max: self::LIST_LENGTH)]
        #[Assert\All([new Assert\Type('integer'), new Assert\Range(min: 0, max: self::DOLBY_VISION_PROFILE_MAX)])]
        public array $dolbyVisionProfiles = [],
        public bool $hdrDisplay = false,
    ) {
    }

    /** @throws \InvalidArgumentException when a name is not a canonical lowercase codec, container or pixel format name */
    public function device(): DownloadDevice
    {
        return new DownloadDevice(
            containers: $this->containers,
            videoCodecs: $this->videoCodecs,
            audioCodecs: $this->audioCodecs,
            maxWidth: $this->maxWidth,
            maxHeight: $this->maxHeight,
            maxAudioChannels: $this->maxAudioChannels,
            maxBitDepth: $this->maxBitDepth,
            pixelFormats: $this->pixelFormats,
            tenBitVideoCodecs: $this->tenBitVideoCodecs,
            pqVideoCodecs: $this->pqVideoCodecs,
            hlgVideoCodecs: $this->hlgVideoCodecs,
            dolbyVisionProfiles: $this->dolbyVisionProfiles,
            hdrDisplay: $this->hdrDisplay,
        );
    }
}
