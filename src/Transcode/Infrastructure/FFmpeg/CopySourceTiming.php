<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\ValueObject\PresentationSelection;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class CopySourceTiming
{
    /** The video codecs a copy passes into MP4 unchanged. */
    public const array VIDEO_CODECS = ['h264', 'hevc', 'vvc'];

    /** How framecrc prints a timestamp a packet does not carry. */
    private const string NO_TIMESTAMP = '-9223372036854775808';

    /** Matroska's default timestamp resolution, so that its rounding alone never converts a copy's audio. */
    private const float AUDIO_DELAY_TOLERANCE = 0.001;

    /**
     * @param string $videoCodec the selected video stream's codec, one of VIDEO_CODECS
     * @param float|null $audioStart when the selected audio starts on the source clock, its encoder priming
     *                               included, or null when unknown or no audio is selected
     */
    private function __construct(
        public float $origin,
        public float $duration,
        public string $videoCodec,
        public ?float $audioStart = null,
    ) {
    }

    /**
     * A copy's audio stays AAC unless the copy converts it, as it does for a Blu-ray title, whose audio
     * is never AAC. A disc's playlist states the title's length, which FFmpeg can only estimate from
     * the transport stream's bitrate.
     *
     * @param array<string, mixed> $probe
     * @param float|null $statedDuration the length the disc's navigation tables state, from the first keyframe
     */
    public static function fromProbe(
        array $probe,
        PresentationSelection $selection,
        ?float $statedDuration = null,
        bool $convertsAudio = false,
    ): self {
        $video = $audio = null;
        foreach ($probe['streams'] ?? [] as $stream) {
            if (($stream['index'] ?? null) === $selection->videoStreamIndex) {
                $video = $stream;
            }
            if ($selection->audioStreamIndex !== null && ($stream['index'] ?? null) === $selection->audioStreamIndex) {
                $audio = $stream;
            }
        }
        $codec = $video['codec_name'] ?? null;
        if (($video['codec_type'] ?? null) !== 'video' || !is_string($codec) || !in_array($codec, self::VIDEO_CODECS, true)
            || ($selection->audioStreamIndex !== null && (($audio['codec_type'] ?? null) !== 'audio'
                || (!$convertsAudio && ($audio['codec_name'] ?? null) !== 'aac')))) {
            throw new RuntimeException('The selected source streams no longer support copy delivery.');
        }
        $origin = null;
        foreach ($probe['packets'] ?? [] as $packet) {
            if (($packet['stream_index'] ?? null) === $selection->videoStreamIndex
                && is_numeric($packet['pts_time'] ?? null) && str_contains($packet['flags'] ?? '', 'K')) {
                $origin = (float) $packet['pts_time'];
                break;
            }
        }
        if ($origin === null || !is_finite($origin) || $origin < 0) {
            throw new RuntimeException('The source video has no verified initial keyframe.');
        }
        $end = null;
        $tag = $video['tags']['DURATION'] ?? null;
        if ($statedDuration !== null) {
            $end = $origin + $statedDuration;
        } elseif (is_string($tag) && preg_match('/^(\d+):([0-5]\d):([0-5]\d(?:\.\d+)?)$/D', $tag, $parts) === 1) {
            $end = (float) $parts[1] * 3600 + (float) $parts[2] * 60 + (float) $parts[3];
        } elseif (is_numeric($video['duration'] ?? null) && is_numeric($video['start_time'] ?? null)) {
            $end = (float) $video['start_time'] + (float) $video['duration'];
        } elseif (is_numeric($probe['format']['duration'] ?? null)) {
            $end = (float) $probe['format']['duration'];
        }
        if ($end === null || !is_finite($end) || $end <= $origin) {
            throw new RuntimeException('The source video has no verified duration.');
        }
        return new self($origin, $end - $origin, $codec, self::audioStart($probe, $selection->audioStreamIndex, $audio));
    }

    /**
     * How long after a boundary on the source clock the selected audio starts, encoder priming included;
     * zero when it starts at or before the boundary or its start is unknown.
     */
    public function audioDelay(float $boundary): float
    {
        return $this->audioStart === null ? 0.0 : max(0.0, $this->audioStart - $boundary);
    }

    /**
     * Whether a copy from the boundary must convert its audio to keep it in sync. MP4 delays a track
     * whose first packet starts after the presentation's start with an empty edit, and Chromium's
     * Media Source ignores an empty edit, so a copied AAC stream would play early by the delay. AAC
     * priming puts the first packet one frame, 1024 samples, before the first audible sample, so audio
     * that becomes audible within a frame of the boundary still starts before it.
     */
    public function audioStartsAfter(float $boundary): bool
    {
        return $this->audioDelay($boundary) > self::AUDIO_DELAY_TOLERANCE;
    }

    /**
     * The earliest packet time of the selected audio among the probed packets, or its stream's start
     * when none of its packets is among them.
     *
     * @param array<string, mixed> $probe
     */
    private static function audioStart(array $probe, ?int $index, mixed $stream): ?float
    {
        if ($index === null) {
            return null;
        }
        $times = [];
        foreach ($probe['packets'] ?? [] as $packet) {
            if (($packet['stream_index'] ?? null) === $index && is_numeric($packet['pts_time'] ?? null)) {
                $times[] = (float) $packet['pts_time'];
            }
        }
        $start = $times === [] ? (is_array($stream) ? $stream['start_time'] ?? null : null) : min($times);

        return is_numeric($start) && is_finite((float) $start) ? (float) $start : null;
    }

    /**
     * The keyframes of a framecrc listing of one stream. Its `#tb 0: num/den` header gives the
     * time base and each `0, dts, pts, duration, size, crc` line one packet. A packet without
     * pts, as AVI and ASF store them, takes its dts. Malformed lines, lines before the header
     * and the side data framecrc appends are ignored.
     *
     * @return list<array{key_frame: int, best_effort_timestamp_time: float}>
     */
    public static function keyframes(string $listing): array
    {
        $timeBase = null;
        $frames = [];
        foreach (explode("\n", $listing) as $line) {
            if (preg_match('~^#tb 0: (\d+)/([1-9]\d*)$~D', trim($line), $base) === 1) {
                $timeBase = [(int) $base[1], (float) $base[2]];
                continue;
            }
            $fields = array_map(trim(...), explode(',', $line));
            if ($timeBase === null || count($fields) < 6 || $fields[0] !== '0' || !self::isKeyPacket($fields)) {
                continue;
            }
            $ticks = $fields[2] === self::NO_TIMESTAMP ? $fields[1] : $fields[2];
            if ($ticks !== self::NO_TIMESTAMP && preg_match('/^-?\d+$/D', $ticks) === 1) {
                $frames[] = ['key_frame' => 1, 'best_effort_timestamp_time' => (int) $ticks * $timeBase[0] / $timeBase[1]];
            }
        }

        return $frames;
    }

    /**
     * framecrc appends an `F=0x..` field only when a packet's flags differ from the key flag
     * alone, so a packet is a keyframe when that field is absent or carries the key bit.
     *
     * @param list<string> $fields
     */
    private static function isKeyPacket(array $fields): bool
    {
        $flags = $fields[6] ?? '';

        return !str_starts_with($flags, 'F=0x') || (intval(substr($flags, 4), 16) & 1) === 1;
    }

    /** @param list<array<string, mixed>> $frames */
    public function targetDuration(array $frames): float
    {
        $previous = $this->origin;
        $gap = 0.0;
        foreach ($frames as $frame) {
            if (!is_numeric($frame['best_effort_timestamp_time'] ?? null)) {
                continue;
            }
            $time = (float) $frame['best_effort_timestamp_time'];
            $gap = max($gap, $time - $previous);
            $previous = $time;
        }

        return $this->targetDurationForGap(max($gap, $this->origin + $this->duration - $previous));
    }

    /**
     * The target duration for a source whose keyframes lie at most `$keyframeGap` apart, the last of them
     * at most that far before the end, as a Blu-ray title's EP map bounds them: a 6 s segment is cut
     * at the next keyframe.
     */
    public function targetDurationForGap(float $keyframeGap): float
    {
        return max(1.0, min($this->duration, 6.0 + $keyframeGap) |> ceil(...));
    }

    /** @param list<array<string, mixed>> $packets */
    public function boundary(array $packets, float $position): float
    {
        $target = $this->origin + $position;
        $boundary = null;
        $previous = null;
        foreach ($packets as $packet) {
            if (!is_numeric($packet['pts_time'] ?? $packet['best_effort_timestamp_time'] ?? null)
                || (!str_contains($packet['flags'] ?? '', 'K') && ($packet['key_frame'] ?? null) !== 1)) {
                continue;
            }
            $time = (float) ($packet['pts_time'] ?? $packet['best_effort_timestamp_time']);
            if (is_finite($time) && $time >= $this->origin && $time <= $target + 0.000001) {
                if ($boundary === null || $time > $boundary) {
                    $previous = $boundary;
                    $boundary = $time;
                } elseif ($time < $boundary && ($previous === null || $time > $previous)) {
                    $previous = $time;
                }
            }
        }
        // AAC packets may begin just after a video keyframe. Keep one earlier GOP
        // so a cursor on or near that keyframe has audio pre-roll without retiming.
        return $previous ?? $boundary ?? throw new RuntimeException('No source keyframe was found for the requested position.');
    }
}
