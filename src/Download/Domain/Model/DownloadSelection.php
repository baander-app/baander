<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use InvalidArgumentException;

/**
 * What a member asked a download to be, fixed when the download is created: the source file
 * untouched, or a conversion with its resolution, video codec, one rate mode, the tracks it
 * carries and whether it keeps HDR. Tracks are the source's stream indexes. Whether the item and
 * the device can have these choices is decided before the download exists.
 */
final readonly class DownloadSelection
{
    /**
     * @param list<int> $audioStreams
     * @param list<int> $subtitleStreams text subtitles the file carries as tracks
     */
    private function __construct(
        public bool $original,
        public ?string $resolution,
        public ?string $videoCodec,
        public ?RateMode $rateMode,
        public ?int $rateValue,
        public array $audioStreams,
        public array $subtitleStreams,
        public ?int $burnInSubtitleStream,
        public bool $keepHdr,
    ) {
    }

    /** The source file, byte for byte, with every track it has. */
    public static function original(): self
    {
        return new self(true, null, null, null, null, [], [], null, false);
    }

    /**
     * @param string $resolution a quality ladder tier name, or the source's own size
     * @param list<int> $audioStreams at least one
     * @param list<int> $subtitleStreams
     *
     * @throws InvalidArgumentException when a value is blank, not positive or names a stream twice
     */
    public static function converted(
        string $resolution,
        string $videoCodec,
        RateMode $rateMode,
        int $rateValue,
        array $audioStreams,
        array $subtitleStreams = [],
        ?int $burnInSubtitleStream = null,
        bool $keepHdr = false,
    ): self {
        if (trim($resolution) === '' || trim($videoCodec) === '') {
            throw new InvalidArgumentException('A converted download names its resolution and video codec.');
        }
        if ($rateValue <= 0) {
            throw new InvalidArgumentException('A converted download\'s rate is positive.');
        }
        if ($audioStreams === []) {
            throw new InvalidArgumentException('A converted download carries at least one audio track.');
        }
        $streams = [...$audioStreams, ...$subtitleStreams, ...($burnInSubtitleStream === null ? [] : [$burnInSubtitleStream])];
        if (min($streams) < 0 || count(array_unique($streams)) !== count($streams)) {
            throw new InvalidArgumentException('Each stream index is a distinct, non-negative stream of the source.');
        }

        return new self(false, $resolution, $videoCodec, $rateMode, $rateValue, $audioStreams, $subtitleStreams, $burnInSubtitleStream, $keepHdr);
    }

    /**
     * @param array<string, mixed> $stored
     *
     * @throws InvalidArgumentException when the stored selection breaks an invariant
     */
    public static function fromArray(array $stored): self
    {
        if ($stored['original'] === true) {
            return self::original();
        }

        return self::converted(
            (string) $stored['resolution'],
            (string) $stored['videoCodec'],
            RateMode::from((string) $stored['rateMode']),
            (int) $stored['rateValue'],
            array_map(intval(...), $stored['audioStreams']),
            array_map(intval(...), $stored['subtitleStreams']),
            $stored['burnInSubtitleStream'] === null ? null : (int) $stored['burnInSubtitleStream'],
            (bool) $stored['keepHdr'],
        );
    }

    /** @return array{original: bool, resolution: ?string, videoCodec: ?string, rateMode: ?string, rateValue: ?int, audioStreams: list<int>, subtitleStreams: list<int>, burnInSubtitleStream: ?int, keepHdr: bool} */
    public function toArray(): array
    {
        return [
            'original' => $this->original,
            'resolution' => $this->resolution,
            'videoCodec' => $this->videoCodec,
            'rateMode' => $this->rateMode?->value,
            'rateValue' => $this->rateValue,
            'audioStreams' => $this->audioStreams,
            'subtitleStreams' => $this->subtitleStreams,
            'burnInSubtitleStream' => $this->burnInSubtitleStream,
            'keepHdr' => $this->keepHdr,
        ];
    }
}
