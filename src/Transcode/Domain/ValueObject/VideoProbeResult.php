<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

use JsonSerializable;

final readonly class VideoProbeResult implements JsonSerializable
{
    public int $audioChannels;
    public string $audioCodec;
    public int $audioSampleRate;
    public string $audioChannelLayout;

    /**
     * @param array<AudioStreamInfo> $audioStreams All audio streams found by FFprobe
     * @param array<SubtitleTrackInfo> $subtitleStreams All subtitle streams found by FFprobe
     */
    public function __construct(
        public float $duration,
        public int $width,
        public int $height,
        public float $framerate,
        public ?ColorSpace $colorSpace,
        public ?string $colorRange,
        public ?string $pixFmt,
        public int $videoBitrate,
        public string $videoCodec,
        int $audioChannels,
        string $audioCodec,
        int $audioSampleRate,
        public bool $isInterlaced,
        public array $audioStreams = [],
        public array $subtitleStreams = [],
        string $audioChannelLayout = '',
        public ?float $sourceTimestampOrigin = null,
        public ?string $containerFormat = null,
        public ?int $videoStreamIndex = null,
        public ?float $containerStartTime = null,
        public ?float $videoStartTime = null,
        public ?string $videoTimeBase = null,
        /** Selected video end relative to the source clock origin when the video stream itself states it; null when only the container duration is known. */
        public ?float $videoEnd = null,
        public ?int $selectedAudioStreamIndex = null,
        /** @var list<array{start: float, end: float, title: string}> */
        public array $chapters = [],
        /** @var list<array{index: int, filename: string, mimeType: string, codec: string}> */
        public array $fontAttachments = [],
        /** The Dolby Vision profile the video stream's configuration record names; null without one. */
        public ?int $dolbyVisionProfile = null,
        /** The counterclockwise turn of the stream's display matrix in degrees; null without a matrix. The width and height are those after the turn. */
        public ?int $rotation = null,
        /** The width of a pixel of the turned picture as it shows, in units of its height. */
        public float $sampleAspectRatio = 1.0,
    ) {
        $selected = $this->selectedAudioStream();
        $this->audioChannels = $selected->channels ?? $audioChannels;
        $this->audioCodec = $selected->codec ?? $audioCodec;
        $this->audioSampleRate = $selected->sampleRate ?? $audioSampleRate;
        $this->audioChannelLayout = $selected->channelLayout ?? $audioChannelLayout;
    }

    public function selectedAudioStreamOrdinal(): ?int
    {
        foreach (array_values($this->audioStreams) as $ordinal => $stream) {
            if ($this->selectedAudioStreamIndex !== null) {
                if ($stream->streamIndex === $this->selectedAudioStreamIndex) {
                    return $ordinal;
                }
                continue;
            }
            if ($stream->isDefault) {
                return $ordinal;
            }
        }

        if ($this->selectedAudioStreamIndex !== null) {
            throw new \InvalidArgumentException('The requested source audio stream is unavailable.');
        }
        return $this->audioStreams === [] ? null : 0;
    }

    public function withSelectedAudioStream(?int $index): self
    {
        return self::fromSerialized([...$this->jsonSerialize(), 'selectedAudioStreamIndex' => $index]);
    }

    public function selectedAudioStream(): ?AudioStreamInfo
    {
        $ordinal = $this->selectedAudioStreamOrdinal();

        return $ordinal === null ? null : array_values($this->audioStreams)[$ordinal];
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromProbeOutput(array $raw): self
    {
        $streams = $raw['streams'] ?? [];
        $format = $raw['format'] ?? [];

        $videoStream = [];
        $audioStream = [];
        $audioStreams = [];
        $subtitleStreams = [];
        $fontAttachments = [];

        foreach ($streams as $stream) {
            $codecType = $stream['codec_type'] ?? '';

            if ($codecType === 'video' && empty($videoStream) && empty($stream['disposition']['attached_pic'])) {
                $videoStream = $stream;
            }

            if ($codecType === 'audio') {
                $audioInfo = AudioStreamInfo::fromProbeStream($stream);
                $audioStreams[] = $audioInfo;
                if (empty($audioStream)) {
                    $audioStream = $stream;
                }
            }

            if ($codecType === 'attachment') {
                $font = self::fontAttachment($stream);
                if ($font !== null) {
                    $fontAttachments[] = $font;
                }
            }

            if ($codecType === 'subtitle') {
                $subtitleStreams[] = SubtitleTrackInfo::fromProbeStream($stream);
            }
        }

        // Fallback: if no codec_type, use index-based heuristic
        if (
            empty($videoStream) && isset($streams[0]) && !isset($streams[0]['codec_type'])
            && empty($streams[0]['disposition']['attached_pic'])
        ) {
            $videoStream = $streams[0];
        }
        if (empty($audioStream) && isset($streams[1])) {
            $audioStream = $streams[1];
        }

        // Resolve ColorSpace
        $colorSpace = null;
        if (isset($raw['colorSpace']) && is_array($raw['colorSpace'])) {
            $colorSpace = ColorSpace::fromArray($raw['colorSpace']);
        } else {
            $colorSpace = ColorSpace::fromProbeValues(
                $videoStream['color_primaries'] ?? null,
                $videoStream['color_transfer'] ?? null,
                $videoStream['color_space'] ?? null,
            );
        }

        $pixFmt = $videoStream['pix_fmt'] ?? null;

        $fieldOrder = $videoStream['field_order'] ?? '';
        $isInterlaced = in_array($fieldOrder, ['tt', 'bb', 'tb', 'bt'], true);

        $rotation = self::rotationIn($videoStream['side_data_list'] ?? null);
        $frame = [(int) ($videoStream['width'] ?? 0), (int) ($videoStream['height'] ?? 0)];
        [$width, $height] = self::isQuarterTurn($rotation) ? array_reverse($frame) : $frame;

        $sourceTimestampOrigin = self::verifiedSourceTimestampOrigin($format, $videoStream, $raw['packets'] ?? []);
        $videoEnd = self::selectedVideoEndpoint($format, $videoStream, $sourceTimestampOrigin);

        return new self(
            duration: $videoEnd ?? (float) ($format['duration'] ?? 0.0) - ($sourceTimestampOrigin ?? 0.0),
            width: $width,
            height: $height,
            framerate: self::streamFramerate($videoStream),
            colorSpace: $colorSpace,
            colorRange: $videoStream['color_range'] ?? null,
            pixFmt: $pixFmt,
            videoBitrate: (int) ($videoStream['bit_rate'] ?? 0),
            videoCodec: $videoStream['codec_name'] ?? 'unknown',
            audioChannels: (int) ($audioStream['channels'] ?? 2),
            audioCodec: $audioStream['codec_name'] ?? 'unknown',
            audioSampleRate: (int) ($audioStream['sample_rate'] ?? 48_000),
            isInterlaced: $isInterlaced,
            audioStreams: $audioStreams,
            subtitleStreams: $subtitleStreams,
            audioChannelLayout: (string) ($audioStream['channel_layout'] ?? ''),
            sourceTimestampOrigin: $sourceTimestampOrigin,
            containerFormat: is_string($format['format_name'] ?? null) ? $format['format_name'] : null,
            videoStreamIndex: isset($videoStream['index']) ? (int) $videoStream['index'] : null,
            containerStartTime: is_numeric($format['start_time'] ?? null) ? (float) $format['start_time'] : null,
            videoStartTime: is_numeric($videoStream['start_time'] ?? null) ? (float) $videoStream['start_time'] : null,
            videoTimeBase: $videoStream['time_base'] ?? null,
            videoEnd: $videoEnd,
            chapters: self::normalizeChapters(
                $raw['chapters'] ?? [],
                $sourceTimestampOrigin ?? (float) ($format['start_time'] ?? 0.0),
                $videoEnd ?? (float) ($format['duration'] ?? 0.0) - ($sourceTimestampOrigin ?? 0.0),
            ),
            fontAttachments: $fontAttachments,
            dolbyVisionProfile: self::dolbyVisionProfile($videoStream['side_data_list'] ?? null),
            rotation: $rotation,
            sampleAspectRatio: self::sampleAspectRatio($videoStream['sample_aspect_ratio'] ?? null, self::isQuarterTurn($rotation)),
        );
    }

    /** The frame FFmpeg decodes into memory. */
    public function frame(): SourceFrame
    {
        return new SourceFrame($this->width, $this->height, $this->sampleAspectRatio, $this->isTurned());
    }

    /** The ratio as ffprobe prints it, `0:1` when the stream names none; a quarter turn swaps its sides. */
    private static function sampleAspectRatio(mixed $ratio, bool $quarterTurn): float
    {
        if (!is_string($ratio) || preg_match('/\A([1-9]\d*):([1-9]\d*)\z/', $ratio, $sides) !== 1) {
            return 1.0;
        }

        return $quarterTurn ? (int) $sides[2] / (int) $sides[1] : (int) $sides[1] / (int) $sides[2];
    }

    /** The turn of the last display matrix in a stream's or a frame's side data, as ffprobe prints it. */
    public static function rotationIn(mixed $sideData): ?int
    {
        $rotation = is_array($sideData) ? array_column($sideData, 'rotation') |> array_last(...) : null;

        return is_numeric($rotation) ? (int) round((float) $rotation) : null;
    }

    /** Whether FFmpeg turns or mirrors each frame it decodes into memory. */
    public function isTurned(): bool
    {
        return $this->rotation !== null;
    }

    /** Whether a turn swaps the picture's sides. */
    public static function isQuarterTurn(?int $rotation): bool
    {
        return abs($rotation ?? 0) % 180 === 90;
    }

    /** The profile a stream's Dolby Vision configuration record names, among its side data. */
    private static function dolbyVisionProfile(mixed $sideData): ?int
    {
        $record = array_find(is_array($sideData) ? $sideData : [], static fn (mixed $data): bool => is_array($data) && is_int($data['dv_profile'] ?? null));

        return is_array($record) ? $record['dv_profile'] : null;
    }

    /**
     * Construct from a previously serialized array (JSONB deserialization).
     *
     * Handles both legacy format (flat colorPrimaries/colorTransfer/colorMatrix
     * keys) and new format (nested colorSpace object).
     * @param array<string, mixed> $data
     */
    public static function fromSerialized(array $data): self
    {
        $colorSpace = null;
        if (isset($data['colorSpace']) && is_array($data['colorSpace'])) {
            $colorSpace = ColorSpace::fromArray($data['colorSpace']);
        } else {
            $colorSpace = ColorSpace::fromProbeValues(
                $data['colorPrimaries'] ?? null,
                $data['colorTransfer'] ?? null,
                $data['colorMatrix'] ?? null,
            );
        }

        $audioStreams = [];
        foreach ($data['audioStreams'] ?? [] as $streamData) {
            $audioStreams[] = AudioStreamInfo::fromSerialized($streamData);
        }

        $subtitleStreams = [];
        foreach ($data['subtitleStreams'] ?? [] as $trackData) {
            $subtitleStreams[] = SubtitleTrackInfo::fromSerialized($trackData);
        }

        return new self(
            duration: (float) ($data['duration'] ?? 0.0),
            width: (int) ($data['width'] ?? 0),
            height: (int) ($data['height'] ?? 0),
            framerate: (float) ($data['framerate'] ?? 0.0),
            colorSpace: $colorSpace,
            colorRange: $data['colorRange'] ?? null,
            pixFmt: $data['pixFmt'] ?? null,
            videoBitrate: (int) ($data['videoBitrate'] ?? 0),
            videoCodec: $data['videoCodec'] ?? 'unknown',
            audioChannels: (int) ($data['audioChannels'] ?? 2),
            audioCodec: $data['audioCodec'] ?? 'unknown',
            audioSampleRate: (int) ($data['audioSampleRate'] ?? 48_000),
            isInterlaced: (bool) ($data['isInterlaced'] ?? false),
            audioStreams: $audioStreams,
            subtitleStreams: $subtitleStreams,
            audioChannelLayout: (string) ($data['audioChannelLayout'] ?? ''),
            sourceTimestampOrigin: self::nonnegativeTimestamp($data['sourceTimestampOrigin'] ?? null),
            containerFormat: isset($data['containerFormat']) ? (string) $data['containerFormat'] : null,
            videoStreamIndex: isset($data['videoStreamIndex']) ? (int) $data['videoStreamIndex'] : null,
            containerStartTime: isset($data['containerStartTime']) ? (float) $data['containerStartTime'] : null,
            videoStartTime: isset($data['videoStartTime']) ? (float) $data['videoStartTime'] : null,
            videoTimeBase: $data['videoTimeBase'] ?? null,
            videoEnd: self::positiveEnd($data['videoEnd'] ?? null),
            selectedAudioStreamIndex: $data['selectedAudioStreamIndex'] ?? null,
            chapters: $data['chapters'] ?? [],
            fontAttachments: array_values(array_filter(array_map(self::fontAttachment(...), $data['fontAttachments'] ?? []))),
            dolbyVisionProfile: is_int($data['dolbyVisionProfile'] ?? null) ? $data['dolbyVisionProfile'] : null,
            rotation: is_int($data['rotation'] ?? null) ? $data['rotation'] : null,
            sampleAspectRatio: (float) ($data['sampleAspectRatio'] ?? 1.0),
        );
    }

    /**
     * @param array<string, mixed> $format
     * @param array<string, mixed> $videoStream
     */
    private static function verifiedSourceTimestampOrigin(array $format, array $videoStream, mixed $packets): ?float
    {
        $formatName = $format['format_name'] ?? null;
        $rate = self::streamFramerate($videoStream);
        $start = self::nonnegativeTimestamp($format['start_time'] ?? null);
        $end = self::nonnegativeTimestamp($format['duration'] ?? null);
        if (
            !is_string($formatName) || !in_array('matroska', explode(',', $formatName), true)
            || ($videoStream['codec_type'] ?? null) !== 'video'
            || ($videoStream['codec_name'] ?? null) !== 'h264' || ($videoStream['has_b_frames'] ?? null) !== 0
            || !is_finite($rate) || $rate <= 0.0 || $rate >= 1.0
            || !is_int($videoStream['index'] ?? null) || $videoStream['index'] < 0 || $start === null || $end === null
            || !is_array($packets) || !array_is_list($packets) || count($packets) > 128
        ) {
            return null;
        }
        foreach ($packets as $packet) {
            if (!is_array($packet) || ($packet['stream_index'] ?? null) !== $videoStream['index']) {
                continue;
            }
            $origin = self::nonnegativeTimestamp($packet['pts_time'] ?? null);
            $flags = $packet['flags'] ?? null;
            if (
                $origin === null || !is_string($flags) || !str_contains($flags, 'K') || str_contains($flags, 'D')
                || $end <= $origin || $start < $origin || ($start === $origin && $origin === 0.0)
            ) {
                return null;
            }
            return $origin;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $format
     * @param array<string, mixed> $video
     */
    private static function selectedVideoEndpoint(array $format, array $video, ?float $verifiedOrigin): ?float
    {
        if (($video['codec_type'] ?? null) !== 'video' || !is_string($format['format_name'] ?? null)) {
            return null;
        }
        $origin = $verifiedOrigin ?? self::nonnegativeTimestamp($format['start_time'] ?? null);
        if ($origin === null) {
            return null;
        }
        $formats = explode(',', $format['format_name']);
        if (in_array('mov', $formats, true) || in_array('mp4', $formats, true)) {
            $start = self::streamTime($video, 'start_pts', 'start_time');
            $span = self::streamTime($video, 'duration_ts', 'duration');
            if ($start === null || $span === null || $span <= 0.0 || $start < $origin) {
                return null;
            }
            $end = $start + $span;
        } elseif (in_array('matroska', $formats, true)) {
            // FFmpeg's Matroska track tag records the presentation end, while
            // stream duration may have been inferred from the entire container.
            $tag = is_array($video['tags'] ?? null) ? ($video['tags']['DURATION'] ?? null) : null;
            if (
                !is_string($tag)
                || preg_match(
                    '/^([0-9]{2,}):([0-5][0-9]):([0-5][0-9])(?:\.([0-9]{1,9}))?$/D',
                    $tag,
                    $parts,
                ) !== 1
            ) {
                return null;
            }
            $end = (float) $parts[1] * 3600 + (float) $parts[2] * 60 + (float) $parts[3];
            if (isset($parts[4])) {
                $end += (float) ('0.' . $parts[4]);
            }
            if ($end > PHP_INT_MAX) {
                return null;
            }
        } else {
            return null;
        }
        $endpoint = $end - $origin;

        return is_finite($endpoint) && $endpoint > 0.0 ? $endpoint : null;
    }

    /** @param array<string, mixed> $stream */
    private static function streamTime(array $stream, string $ticksKey, string $secondsKey): ?float
    {
        $seconds = array_key_exists($secondsKey, $stream) ? self::finiteTimestamp($stream[$secondsKey]) : null;
        if (array_key_exists($secondsKey, $stream) && $seconds === null) {
            return null;
        }
        if (!array_key_exists($ticksKey, $stream)) {
            return $seconds;
        }
        $ticks = $stream[$ticksKey];
        $base = $stream['time_base'] ?? null;
        if (
            (!is_int($ticks) && !is_string($ticks)) || filter_var($ticks, FILTER_VALIDATE_INT) === false
            || !is_string($base) || preg_match('/^([1-9][0-9]*)\/([1-9][0-9]*)$/D', $base, $parts) !== 1
            || filter_var($parts[1], FILTER_VALIDATE_INT) === false || filter_var($parts[2], FILTER_VALIDATE_INT) === false
        ) {
            return null;
        }
        $rational = (float) $ticks * (float) $parts[1] / (float) $parts[2];
        // FFprobe prints textual seconds to six decimal places.
        if (!is_finite($rational) || ($seconds !== null && abs($rational - $seconds) > 0.0000005 + PHP_FLOAT_EPSILON)) {
            return null;
        }

        return $rational;
    }

    /**
     * @param mixed $chapters
     * @return list<array{start: float, end: float, title: string}>
     */
    private static function normalizeChapters(mixed $chapters, float $origin, float $duration): array
    {
        if (!is_array($chapters) || !is_finite($duration) || $duration <= 0.0) {
            return [];
        }
        $result = [];
        foreach (array_slice($chapters, 0, 1000) as $chapter) {
            if (!is_array($chapter)) {
                continue;
            }
            $start = self::finiteTimestamp($chapter['start_time'] ?? null);
            $end = self::finiteTimestamp($chapter['end_time'] ?? null);
            if ($start === null || $end === null || $end <= $start || $end <= $origin || $start - $origin >= $duration) {
                continue;
            }
            $result[] = [
                'start' => max(0.0, $start - $origin),
                'end' => min($duration, $end - $origin),
                'title' => is_string($chapter['tags']['title'] ?? null) ? $chapter['tags']['title'] : '',
            ];
        }
        usort($result, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);

        return $result;
    }

    private static function finiteTimestamp(mixed $value): ?float
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            return null;
        }
        $timestamp = (float) $value;

        return is_finite($timestamp) ? $timestamp : null;
    }

    private static function nonnegativeTimestamp(mixed $value): ?float
    {
        $timestamp = self::finiteTimestamp($value);

        return $timestamp !== null && $timestamp >= 0.0 ? $timestamp : null;
    }

    private static function positiveEnd(mixed $value): ?float
    {
        $timestamp = self::finiteTimestamp($value);

        return $timestamp !== null && $timestamp > 0.0 ? $timestamp : null;
    }

    /**
     * Prefer the average rate ffprobe derives from the stream's frames and
     * duration. Its r_frame_rate is a guessed base rate that overstates
     * sub-1 fps streams: in Matroska from FFmpeg 7 on, and in MPEG-TS on every
     * version. Both agree for ordinary, interlaced and B-frame sources. The
     * guessed rate remains the fallback when no average is known.
     *
     * @param array<string, mixed> $videoStream
     */
    private static function streamFramerate(array $videoStream): float
    {
        $average = self::parseFramerate($videoStream['avg_frame_rate'] ?? null);

        return is_finite($average) && $average > 0.0 ? $average : self::parseFramerate($videoStream['r_frame_rate'] ?? null);
    }

    private static function parseFramerate(mixed $rate): float
    {
        if (!is_string($rate) || $rate === '') {
            return 0.0;
        }

        if (str_contains($rate, '/')) {
            $parts = explode('/', $rate);
            if (count($parts) !== 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
                return 0.0;
            }
            $numerator = (float) $parts[0];
            $denominator = (float) $parts[1];

            return $denominator > 0 ? $numerator / $denominator : 0.0;
        }

        return is_numeric($rate) ? (float) $rate : 0.0;
    }

    /**
     * @param array<string, mixed> $stream
     * @return array{index: int, filename: string, mimeType: string, codec: string}|null
     */
    private static function fontAttachment(array $stream): ?array
    {
        $index = $stream['index'] ?? null;
        $mime = $stream['tags']['mimetype'] ?? $stream['mimeType'] ?? '';
        $codec = $stream['codec_name'] ?? $stream['codec'] ?? '';
        $filename = $stream['tags']['filename'] ?? $stream['filename'] ?? '';
        if (!is_int($index) || $index < 0 || !is_string($mime) || !is_string($codec) || !is_string($filename)) {
            return null;
        }
        if (!in_array(strtolower($mime), [
            'application/x-truetype-font', 'application/x-font-ttf', 'font/ttf',
            'application/vnd.ms-opentype', 'application/x-font-opentype', 'font/otf',
        ], true) || !in_array($codec, ['ttf', 'otf'], true)) {
            return null;
        }

        return ['index' => $index, 'filename' => basename($filename), 'mimeType' => strtolower($mime), 'codec' => $codec];
    }

    public function isHdr(): bool
    {
        return $this->colorSpace !== null && $this->colorSpace->isHdr();
    }

    public function hasAudio(): bool
    {
        return $this->audioStreams !== [];
    }

    public function isSurround(): bool
    {
        return $this->audioChannels > 2;
    }

    public function is51(): bool
    {
        return $this->audioChannels === 6;
    }

    public function is71(): bool
    {
        return $this->audioChannels === 8;
    }

    /**
     * @return string[] BCP-47 language tags for all discovered audio streams
     */
    public function getAvailableAudioLanguages(): array
    {
        return array_map(static fn(AudioStreamInfo $s) => $s->language, $this->audioStreams);
    }

    /**
     * @return string[] BCP-47 language tags for all discovered subtitle streams
     */
    public function getAvailableSubtitleLanguages(): array
    {
        return array_map(static fn(SubtitleTrackInfo $s) => $s->language, $this->subtitleStreams);
    }

    public function hasAudioLanguage(string $language): bool
    {
        return in_array($language, $this->getAvailableAudioLanguages(), true);
    }

    public function hasSubtitleLanguage(string $language): bool
    {
        return in_array($language, $this->getAvailableSubtitleLanguages(), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'duration' => $this->duration,
            'containerFormat' => $this->containerFormat,
            'videoStreamIndex' => $this->videoStreamIndex,
            'containerStartTime' => $this->containerStartTime,
            'videoStartTime' => $this->videoStartTime,
            'videoTimeBase' => $this->videoTimeBase,
            'videoEnd' => $this->videoEnd,
            'selectedAudioStreamIndex' => $this->selectedAudioStreamIndex,
            'chapters' => $this->chapters,
            'fontAttachments' => $this->fontAttachments,
            'dolbyVisionProfile' => $this->dolbyVisionProfile,
            'rotation' => $this->rotation,
            'sampleAspectRatio' => $this->sampleAspectRatio,
            'sourceTimestampOrigin' => $this->sourceTimestampOrigin,
            'width' => $this->width,
            'height' => $this->height,
            'framerate' => $this->framerate,
            'colorSpace' => $this->colorSpace?->jsonSerialize(),
            // Legacy keys for backward compatibility with existing JSONB rows
            'colorPrimaries' => $this->colorSpace?->primaries,
            'colorTransfer' => $this->colorSpace?->transfer,
            'colorMatrix' => $this->colorSpace?->matrix,
            'colorRange' => $this->colorRange,
            'pixFmt' => $this->pixFmt,
            'videoBitrate' => $this->videoBitrate,
            'videoCodec' => $this->videoCodec,
            'audioChannels' => $this->audioChannels,
            'audioChannelLayout' => $this->audioChannelLayout,
            'audioCodec' => $this->audioCodec,
            'audioSampleRate' => $this->audioSampleRate,
            'isHdr' => $this->isHdr(),
            'isInterlaced' => $this->isInterlaced,
            'audioStreams' => array_map(static fn(AudioStreamInfo $s) => $s->jsonSerialize(), $this->audioStreams),
            'subtitleStreams' => array_map(
                static fn(SubtitleTrackInfo $s) => $s->jsonSerialize(),
                $this->subtitleStreams,
            ),
        ];
    }
}
