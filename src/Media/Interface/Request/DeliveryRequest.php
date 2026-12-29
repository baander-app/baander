<?php

declare(strict_types=1);

namespace App\Media\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\RequestedQuality;
use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    type: 'object',
    properties: [
        'kind' => new OA\Schema(
            type: 'string',
            enum: ['track', 'video', 'spoken'],
        ),
        'id' => new OA\Schema(
            description: 'Public ID of the track or the video. For `spoken`, that of one file of a book or an episode, as `/api/spoken-items/{publicId}` lists them',
            type: 'string',
        ),
        'containers' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                maxLength: DeliveryRequest::CAPABILITY_LENGTH,
            ),
            minItems: 1,
            maxItems: 32,
        ),
        'videoCodecs' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                maxLength: DeliveryRequest::CAPABILITY_LENGTH,
            ),
            maxItems: 32,
            default: [],
        ),
        'audioCodecs' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                maxLength: DeliveryRequest::CAPABILITY_LENGTH,
            ),
            maxItems: 32,
            default: [],
        ),
        'maxWidth' => new OA\Schema(
            type: 'integer',
            nullable: true,
            minimum: 0,
            exclusiveMinimum: true,
            default: null,
        ),
        'maxHeight' => new OA\Schema(
            type: 'integer',
            nullable: true,
            minimum: 0,
            exclusiveMinimum: true,
            default: null,
        ),
        'maxAudioChannels' => new OA\Schema(
            type: 'integer',
            nullable: true,
            minimum: 0,
            exclusiveMinimum: true,
            default: null,
        ),
        'audioStreamIndex' => new OA\Schema(
            type: 'integer',
            nullable: true,
            minimum: 0,
            default: null,
        ),
        'subtitleOffsetMs' => new OA\Schema(type: 'integer', minimum: -10000, maximum: 10000, default: 0),
        'selectedSubtitleRevision' => new OA\Schema(type: 'string', nullable: true, maxLength: 128),
        'selectedSubtitleKey' => new OA\Schema(type: 'string', nullable: true, default: null),
        'subtitleRendererSupported' => new OA\Schema(type: 'boolean', default: true),
        'subtitleBurnIn' => new OA\Schema(type: 'boolean', default: false),
        'transports' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                maxLength: DeliveryRequest::CAPABILITY_LENGTH,
            ),
            maxItems: 32,
            default: ['file'],
        ),
        'maxBitDepth' => new OA\Schema(
            type: 'integer',
            minimum: 8,
            maximum: 16,
            default: 8,
        ),
        'supportsHdr' => new OA\Schema(type: 'boolean', default: false),
        'selectsTracksInFile' => new OA\Schema(
            description: 'The destination picks the audio track `audioStreamIndex` names inside the original file itself, so a track other than the file\'s default still plays from the original file instead of a remux or an encode',
            type: 'boolean',
            default: false,
        ),
        'passthroughAudioCodecs' => new OA\Schema(
            description: 'Audio codecs the destination passes to its output undecoded, such as `ac3`, `eac3`, `dts` and `truehd`. A Blu-ray title copied at the `source` quality keeps an AC-3, E-AC-3, DTS or TrueHD track listed here instead of converting it to stereo AAC',
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                maxLength: DeliveryRequest::CAPABILITY_LENGTH,
            ),
            maxItems: 32,
            default: [],
        ),
        'findsPlacesInMp3' => new OA\Schema(
            description: 'Whether the destination plays from any place of an MP3 file of variable bit rate or without a length header, as mpv does by reading the file up to there. A browser or Media3 lands seconds or minutes away, so without this member a `spoken` file of that kind is delivered as a copy in MP4. No effect on a track or a video',
            type: 'boolean',
            default: false,
        ),
        'pixelFormats' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                maxLength: DeliveryRequest::CAPABILITY_LENGTH,
            ),
            maxItems: 32,
            default: ['yuv420p', 'yuvj420p', 'nv12'],
        ),
        'requestId' => new OA\Schema(
            type: 'string',
            nullable: true,
            default: null,
        ),
        'sourcePlaybackFailed' => new OA\Schema(type: 'boolean', default: false),
        'audioOffsetMs' => new OA\Schema(
            type: 'integer',
            minimum: -10000,
            maximum: 10000,
            default: 0,
        ),
        'qualityTier' => new OA\Schema(
            description: 'A manual quality: `source` delivers the source\'s own frame, a tier name an encode at that tier; null is Auto.',
            type: 'string',
            nullable: true,
            enum: [...RequestedQuality::CHOICES, null],
            default: null,
        ),
        'party' => new OA\Schema(
            description: 'Public ID of the party this playback follows. Once the caller\'s own libraries refuse the media, the party admits it while the caller is a live member of it and the media is its current item or waits in its queue; the URLs the answer returns name the party inside their signature. A stream copy counts against the party\'s transcode slots. Omit it outside a party',
            type: 'string',
            nullable: true,
            default: null,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
    ],
    required: ['kind', 'id', 'containers'],
    component: 'DeliveryRequest',
)]
final readonly class DeliveryRequest
{
    /** The longest container, codec, pixel format or transport name a capability list may carry. */
    public const int CAPABILITY_LENGTH = 32;

    /**
     * @param list<string> $containers
     * @param list<string> $videoCodecs
     * @param list<string> $audioCodecs
     * @param list<string> $transports
     * @param list<string> $pixelFormats
     * @param list<string> $passthroughAudioCodecs
     */
    public function __construct(
        #[Assert\Choice(choices: ['track', 'video', 'spoken'])]
        public string $kind,
        #[Assert\NotBlank]
        public string $id,
        #[Assert\Count(min: 1, max: 32)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::CAPABILITY_LENGTH)])]
        public array $containers,
        #[Assert\Count(max: 32)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::CAPABILITY_LENGTH)])]
        public array $videoCodecs = [],
        #[Assert\Count(max: 32)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::CAPABILITY_LENGTH)])]
        public array $audioCodecs = [],
        #[Assert\Positive]
        public ?int $maxWidth = null,
        #[Assert\Positive]
        public ?int $maxHeight = null,
        #[Assert\Positive]
        public ?int $maxAudioChannels = null,
        #[Assert\PositiveOrZero]
        public ?int $audioStreamIndex = null,
        public bool $subtitleBurnIn = false,
        #[Assert\Count(max: 32)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::CAPABILITY_LENGTH)])]
        public array $transports = ['file'],
        #[Assert\Range(min: 8, max: 16)]
        public int $maxBitDepth = 8,
        public bool $supportsHdr = false,
        #[Assert\Count(max: 32)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::CAPABILITY_LENGTH)])]
        public array $pixelFormats = ['yuv420p', 'yuvj420p', 'nv12'],
        #[Assert\Uuid]
        public ?string $requestId = null,
        public bool $sourcePlaybackFailed = false,
        #[Assert\Range(min: -10000, max: 10000)]
        public int $audioOffsetMs = 0,
        public ?string $qualityTier = null,
        #[Assert\Length(max: 128)]
        public ?string $selectedSubtitleKey = null,
        public bool $subtitleRendererSupported = true,
        #[Assert\Range(min: -10000, max: 10000)]
        public int $subtitleOffsetMs = 0,
        #[Assert\Length(min: 1, max: 128)]
        public ?string $selectedSubtitleRevision = null,
        #[Assert\Length(exactly: PublicId::LENGTH)]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public ?string $party = null,
        public bool $selectsTracksInFile = false,
        #[Assert\Count(max: 32)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::CAPABILITY_LENGTH)])]
        public array $passthroughAudioCodecs = [],
        public bool $findsPlacesInMp3 = false,
    ) {}
}
