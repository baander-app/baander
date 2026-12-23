<?php

declare(strict_types=1);

namespace App\Download\Interface\Request;

use App\Download\Application\DTO\RequestedDownloadSelection;
use App\Download\Application\DTO\RequestedRate;
use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    description: 'A download\'s video and tracks: the source file untouched (`original`), or a conversion to a resolution and codec at one rate. The resolution, the codec and the tracks are those the choices list for the video.',
    type: 'object',
    properties: [
        'original' => new OA\Schema(description: 'The source file, byte for byte, with every track; the other fields are then ignored', type: 'boolean', default: false),
        'resolution' => new OA\Schema(description: 'A resolution `id` of the choices', type: 'string', maxLength: DownloadSelectionRequest::NAME_LENGTH, nullable: true),
        'videoCodec' => new OA\Schema(description: 'A `codec` of the choices', type: 'string', maxLength: DownloadSelectionRequest::NAME_LENGTH, nullable: true),
        'rateMode' => new OA\Schema(type: 'string', enum: RequestedRate::MODES, nullable: true),
        'rateValue' => new OA\Schema(
            description: DownloadSelectionRequest::RATE_VALUE,
            type: 'integer',
            format: 'int64',
            minimum: 1,
            nullable: true,
        ),
        'audioStreams' => new OA\Schema(description: 'The `streamIndex` of each audio track a conversion carries, the first one the default. A video with audio needs at least one; a video without any takes an empty list.', type: 'array', items: new OA\Schema(type: 'integer', minimum: 0), maxItems: DownloadSelectionRequest::STREAMS),
        'subtitles' => new OA\Schema(description: 'The `key` of each subtitle track a conversion carries as a soft track, the first one the default. Only a track with `delivery` `soft` can be one.', type: 'array', items: new OA\Schema(type: 'string', maxLength: DownloadSelectionRequest::KEY_LENGTH), maxItems: DownloadSelectionRequest::SUBTITLES, default: []),
        'burnInSubtitle' => new OA\Schema(description: 'The `key` of one subtitle track of either `delivery` to draw into the picture, which `subtitles` then does not name. An estimate\'s samples are measured without it.', type: 'string', maxLength: DownloadSelectionRequest::KEY_LENGTH, default: null, nullable: true),
        'keepHdr' => new OA\Schema(description: 'Whether a conversion keeps the source\'s HDR at 10 bits', type: 'boolean', default: false),
    ],
    component: 'DownloadSelectionRequest',
)]
final readonly class DownloadSelectionRequest
{
    public const int NAME_LENGTH = 16;

    public const int STREAMS = 32;

    public const int SUBTITLES = 128;

    public const int KEY_LENGTH = 64;

    public const string RATE_VALUE = 'The quality level from 1 (lowest) to ' . RequestedRate::QUALITY_LEVELS . ' (highest), the average bitrate in bits per second, at most ' . RequestedRate::HIGHEST_BITRATE . ', or the file size in bytes, at most ' . RequestedRate::LARGEST_SIZE . '. A bitrate or a size covers the whole file, so its audio tracks have to fit too.';

    /**
     * @param list<int> $audioStreams
     * @param list<string> $subtitles
     */
    public function __construct(
        public bool $original = false,
        #[Assert\Length(max: self::NAME_LENGTH)]
        public ?string $resolution = null,
        #[Assert\Length(max: self::NAME_LENGTH)]
        public ?string $videoCodec = null,
        #[Assert\Choice(choices: RequestedRate::MODES)]
        public ?string $rateMode = null,
        #[Assert\Positive]
        public ?int $rateValue = null,
        #[Assert\Count(max: self::STREAMS)]
        #[Assert\All([new Assert\Type('integer'), new Assert\PositiveOrZero()])]
        public array $audioStreams = [],
        #[Assert\Count(max: self::SUBTITLES)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: self::KEY_LENGTH)])]
        public array $subtitles = [],
        #[Assert\Length(max: self::KEY_LENGTH)]
        public ?string $burnInSubtitle = null,
        public bool $keepHdr = false,
    ) {
    }

    public function selection(): RequestedDownloadSelection
    {
        return new RequestedDownloadSelection($this->original, $this->resolution, $this->videoCodec, $this->rateMode, $this->rateValue, $this->audioStreams, $this->subtitles, $this->burnInSubtitle, $this->keepHdr);
    }
}
