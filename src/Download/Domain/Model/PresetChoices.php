<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use InvalidArgumentException;

/**
 * The choices a preset stores. The resolution is a ceiling that a start clamps to the source and
 * the member's cap. Tracks differ per title, so a preset keeps rules rather than tracks: the
 * preferred audio languages in order, a subtitle language or none, and whether to burn it in.
 */
final readonly class PresetChoices
{
    /** @param list<string> $audioLanguages */
    public function __construct(
        public string $resolution,
        public string $videoCodec,
        public RateMode $rateMode,
        public int $rateValue,
        public array $audioLanguages,
        public ?string $subtitleLanguage,
        public bool $burnInSubtitles,
        public bool $keepHdr,
    ) {
        if (trim($resolution) === '' || trim($videoCodec) === '') {
            throw new InvalidArgumentException('A preset names its resolution and video codec.');
        }
        if ($rateValue <= 0) {
            throw new InvalidArgumentException('A preset\'s rate is positive.');
        }
    }

    /** @param array<string, mixed> $stored */
    public static function fromArray(array $stored): self
    {
        return new self(
            (string) $stored['resolution'],
            (string) $stored['videoCodec'],
            RateMode::from((string) $stored['rateMode']),
            (int) $stored['rateValue'],
            array_map(strval(...), $stored['audioLanguages']),
            $stored['subtitleLanguage'] === null ? null : (string) $stored['subtitleLanguage'],
            (bool) $stored['burnInSubtitles'],
            (bool) $stored['keepHdr'],
        );
    }

    /** @return array{resolution: string, videoCodec: string, rateMode: string, rateValue: int, audioLanguages: list<string>, subtitleLanguage: ?string, burnInSubtitles: bool, keepHdr: bool} */
    public function toArray(): array
    {
        return [
            'resolution' => $this->resolution,
            'videoCodec' => $this->videoCodec,
            'rateMode' => $this->rateMode->value,
            'rateValue' => $this->rateValue,
            'audioLanguages' => $this->audioLanguages,
            'subtitleLanguage' => $this->subtitleLanguage,
            'burnInSubtitles' => $this->burnInSubtitles,
            'keepHdr' => $this->keepHdr,
        ];
    }
}
