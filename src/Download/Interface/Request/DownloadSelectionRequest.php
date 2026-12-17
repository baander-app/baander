<?php

declare(strict_types=1);

namespace App\Download\Interface\Request;

use App\Download\Application\DTO\RequestedDownloadSelection;
use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    description: 'A download\'s video and audio: the source file untouched (`original`), or a conversion to a resolution and codec at one rate. The resolution, the codec and the tracks are those the choices list for the video, the tracks by stream index.',
    type: 'object',
    properties: [
        'original' => new OA\Schema(description: 'The source file, byte for byte, with every track; the other fields are then ignored', type: 'boolean', default: false),
        'resolution' => new OA\Schema(description: 'A resolution `id` of the choices', type: 'string', maxLength: DownloadSelectionRequest::NAME_LENGTH, nullable: true),
        'videoCodec' => new OA\Schema(description: 'A `codec` of the choices', type: 'string', maxLength: DownloadSelectionRequest::NAME_LENGTH, nullable: true),
        'rateMode' => new OA\Schema(type: 'string', enum: DownloadSelectionRequest::RATE_MODES, nullable: true),
        'rateValue' => new OA\Schema(
            description: 'The quality level from 1 (lowest) to ' . RequestedDownloadSelection::QUALITY_LEVELS . ' (highest), the average bitrate in bits per second, or the file size in bytes',
            type: 'integer',
            format: 'int64',
            minimum: 1,
            nullable: true,
        ),
        'audioStreams' => new OA\Schema(description: 'The audio tracks a conversion carries, the first one the default', type: 'array', items: new OA\Schema(type: 'integer', minimum: 0), maxItems: DownloadSelectionRequest::STREAMS),
        'keepHdr' => new OA\Schema(description: 'Whether a conversion keeps the source\'s HDR at 10 bits', type: 'boolean', default: false),
    ],
    component: 'DownloadSelectionRequest',
)]
final readonly class DownloadSelectionRequest
{
    public const int NAME_LENGTH = 16;

    public const int STREAMS = 32;

    public const array RATE_MODES = ['quality', 'bitrate', 'size'];

    /** @param list<int> $audioStreams */
    public function __construct(
        public bool $original = false,
        #[Assert\Length(max: self::NAME_LENGTH)]
        public ?string $resolution = null,
        #[Assert\Length(max: self::NAME_LENGTH)]
        public ?string $videoCodec = null,
        #[Assert\Choice(choices: self::RATE_MODES)]
        public ?string $rateMode = null,
        #[Assert\Positive]
        public ?int $rateValue = null,
        #[Assert\Count(max: self::STREAMS)]
        #[Assert\All([new Assert\Type('integer'), new Assert\PositiveOrZero()])]
        public array $audioStreams = [],
        public bool $keepHdr = false,
    ) {
    }

    public function selection(): RequestedDownloadSelection
    {
        return new RequestedDownloadSelection($this->original, $this->resolution, $this->videoCodec, $this->rateMode, $this->rateValue, $this->audioStreams, $this->keepHdr);
    }
}
