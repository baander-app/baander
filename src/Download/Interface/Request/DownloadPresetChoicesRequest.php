<?php

declare(strict_types=1);

namespace App\Download\Interface\Request;

use App\Download\Application\DTO\RequestedPresetChoices;
use App\Download\Application\DTO\RequestedRate;
use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    description: 'The choices a preset stores. The resolution is a ceiling: a start takes the source\'s own frame when it is no larger, and the next tier down when the source or the member\'s cap is smaller. Tracks differ per title, so a preset keeps rules: the audio languages a start takes a track in, in order, and a subtitle language.',
    type: 'object',
    properties: [
        'resolution' => new OA\Schema(description: '`source` for the source\'s own size, or a ladder tier name such as `1080p` or `4K`', type: 'string', maxLength: DownloadSelectionRequest::NAME_LENGTH),
        'videoCodec' => new OA\Schema(description: '`h264`, `hevc`, `av1` or `vvc`', type: 'string', maxLength: DownloadSelectionRequest::NAME_LENGTH),
        'rateMode' => new OA\Schema(type: 'string', enum: RequestedRate::MODES),
        'rateValue' => new OA\Schema(
            description: DownloadSelectionRequest::RATE_VALUE,
            type: 'integer',
            format: 'int64',
            minimum: 1,
        ),
        'audioLanguages' => new OA\Schema(
            description: 'The languages a start takes an audio track in, in order, the first one the default. A title with none of them gets its default track, and one without audio none.',
            type: 'array',
            items: new OA\Schema(type: 'string', maxLength: DownloadPresetChoicesRequest::LANGUAGE_LENGTH, pattern: DownloadPresetChoicesRequest::LANGUAGE_SCHEMA_PATTERN),
            maxItems: DownloadSelectionRequest::STREAMS,
        ),
        'subtitleLanguage' => new OA\Schema(
            description: 'The language a start takes one subtitle track in; null for none. A plain track goes before a forced one or one for the hard of hearing, and the default track before its equals. An image track is taken only to be burned in, and a title with no track in the language gets no subtitles.',
            type: 'string',
            maxLength: DownloadPresetChoicesRequest::LANGUAGE_LENGTH,
            pattern: DownloadPresetChoicesRequest::LANGUAGE_SCHEMA_PATTERN,
            nullable: true,
        ),
        'burnInSubtitles' => new OA\Schema(description: 'Whether the subtitle track is drawn into the picture instead of carried as a soft track', type: 'boolean', default: false),
        'keepHdr' => new OA\Schema(description: 'Whether a download keeps the source\'s HDR at 10 bits; an SDR source makes an SDR download', type: 'boolean', default: false),
    ],
    required: ['resolution', 'videoCodec', 'rateMode', 'rateValue'],
    component: 'DownloadPresetChoicesRequest',
)]
final readonly class DownloadPresetChoicesRequest
{
    public const int LANGUAGE_LENGTH = 35;

    public const string LANGUAGE_SCHEMA_PATTERN = '^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$';

    /** @param list<string> $audioLanguages */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: DownloadSelectionRequest::NAME_LENGTH)]
        public string $resolution = '',
        #[Assert\NotBlank]
        #[Assert\Length(max: DownloadSelectionRequest::NAME_LENGTH)]
        public string $videoCodec = '',
        #[Assert\Choice(choices: RequestedRate::MODES)]
        public string $rateMode = '',
        #[Assert\Positive]
        public int $rateValue = 0,
        #[Assert\Count(max: DownloadSelectionRequest::STREAMS)]
        #[Assert\All([
            new Assert\Type('string'),
            new Assert\Length(max: self::LANGUAGE_LENGTH),
            new Assert\Regex(pattern: '/' . self::LANGUAGE_SCHEMA_PATTERN . '/D'),
        ])]
        public array $audioLanguages = [],
        #[Assert\Length(max: self::LANGUAGE_LENGTH)]
        #[Assert\Regex(pattern: '/' . self::LANGUAGE_SCHEMA_PATTERN . '/D')]
        public ?string $subtitleLanguage = null,
        public bool $burnInSubtitles = false,
        public bool $keepHdr = false,
    ) {
    }

    public function choices(): RequestedPresetChoices
    {
        return new RequestedPresetChoices(
            $this->resolution,
            $this->videoCodec,
            $this->rateMode,
            $this->rateValue,
            $this->audioLanguages,
            $this->subtitleLanguage,
            $this->burnInSubtitles,
            $this->keepHdr,
        );
    }
}
