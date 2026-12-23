<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use InvalidArgumentException;

/**
 * What a member asked a download to be, fixed when the download is created: the source file
 * untouched, or a conversion with its resolution, video codec, one rate mode, the tracks it
 * carries and whether it keeps HDR. Audio tracks are the source's stream indexes; subtitle tracks
 * are the keys of the video's subtitle inventory, because a file beside the video has no stream.
 * Whether the item and the device can have these choices is decided before the download exists.
 */
final readonly class DownloadSelection
{
    /**
     * @param list<int> $audioStreams
     * @param list<int> $copiedAudioStreams those of the audio streams the device plays as they are
     * @param list<string> $subtitles
     */
    private function __construct(
        public bool $original,
        public ?string $resolution,
        public ?string $videoCodec,
        public ?RateMode $rateMode,
        public ?int $rateValue,
        public array $audioStreams,
        public array $copiedAudioStreams,
        public array $subtitles,
        public ?string $burnInSubtitle,
        public bool $keepHdr,
    ) {
    }

    /** The source file, byte for byte, with every track it has. */
    public static function original(): self
    {
        return new self(true, null, null, null, null, [], [], [], null, false);
    }

    /**
     * @param string $resolution a quality ladder tier name, or the source's own size
     * @param list<int> $audioStreams the default track first; empty for a source without audio
     * @param list<string> $subtitles the text subtitles the file carries as tracks, the default track first
     * @param ?string $burnInSubtitle the subtitle drawn into the picture
     * @param list<int> $copiedAudioStreams
     *
     * @throws InvalidArgumentException when a value is blank, not positive or names a track twice
     */
    public static function converted(
        string $resolution,
        string $videoCodec,
        RateMode $rateMode,
        int $rateValue,
        array $audioStreams,
        array $subtitles = [],
        ?string $burnInSubtitle = null,
        bool $keepHdr = false,
        array $copiedAudioStreams = [],
    ): self {
        if (trim($resolution) === '' || trim($videoCodec) === '') {
            throw new InvalidArgumentException('A converted download names its resolution and video codec.');
        }
        if ($rateValue <= 0) {
            throw new InvalidArgumentException('A converted download\'s rate is positive.');
        }
        if (array_any($audioStreams, static fn (int $stream): bool => $stream < 0) || self::repeats($audioStreams)) {
            throw new InvalidArgumentException('Each audio stream index is a distinct, non-negative stream of the source.');
        }
        if (array_diff($copiedAudioStreams, $audioStreams) !== [] || self::repeats($copiedAudioStreams)) {
            throw new InvalidArgumentException('Each copied audio stream is one the download carries.');
        }
        $keys = [...$subtitles, ...($burnInSubtitle === null ? [] : [$burnInSubtitle])];
        if (array_any($keys, static fn (string $key): bool => trim($key) === '') || self::repeats($keys)) {
            throw new InvalidArgumentException('Each subtitle key names a distinct track of the video.');
        }

        return new self(false, $resolution, $videoCodec, $rateMode, $rateValue, $audioStreams, $copiedAudioStreams, $subtitles, $burnInSubtitle, $keepHdr);
    }

    /**
     * The selection with those of its audio streams copied that are among the given ones.
     *
     * @param list<int> $copyable
     */
    public function copying(array $copyable): self
    {
        return clone($this, ['copiedAudioStreams' => array_values(array_intersect($this->audioStreams, $copyable))]);
    }

    /** @param list<int>|list<string> $values */
    private static function repeats(array $values): bool
    {
        return count(array_unique($values)) !== count($values);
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
            array_map(strval(...), $stored['subtitles']),
            $stored['burnInSubtitle'] === null ? null : (string) $stored['burnInSubtitle'],
            (bool) $stored['keepHdr'],
            array_map(intval(...), $stored['copiedAudioStreams']),
        );
    }

    /** @return array{original: bool, resolution: ?string, videoCodec: ?string, rateMode: ?string, rateValue: ?int, audioStreams: list<int>, copiedAudioStreams: list<int>, subtitles: list<string>, burnInSubtitle: ?string, keepHdr: bool} */
    public function toArray(): array
    {
        return [
            'original' => $this->original,
            'resolution' => $this->resolution,
            'videoCodec' => $this->videoCodec,
            'rateMode' => $this->rateMode?->value,
            'rateValue' => $this->rateValue,
            'audioStreams' => $this->audioStreams,
            'copiedAudioStreams' => $this->copiedAudioStreams,
            'subtitles' => $this->subtitles,
            'burnInSubtitle' => $this->burnInSubtitle,
            'keepHdr' => $this->keepHdr,
        ];
    }
}
