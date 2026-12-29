<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Domain\ValueObject\ProbedChapters;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AudioProbeResult
{
    /** From this sampling rate on, a frame of MPEG audio layer III has 1,152 samples, and below it 576. */
    private const int MPEG_1_LOWEST_RATE = 32000;

    /**
     * @param ?float $duration the selected stream's own duration, never one taken from the container
     * @param ?float $containerDuration the container's duration as ffprobe reports it; for Matroska this is the end timestamp
     * @param ?float $containerStartTime the container's first timestamp
     * @param list<array{start: float, end: float, title: string}> $chapters in the order of time and within the length
     */
    public function __construct(
        public string $containerFormat,
        public int $streamIndex,
        public string $codec,
        public ?int $channels = null,
        public ?int $sampleRate = null,
        public ?int $bitrate = null,
        public ?float $duration = null,
        public ?float $containerDuration = null,
        public ?float $containerStartTime = null,
        public array $chapters = [],
    ) {
        if ($containerFormat === '' || $streamIndex < 0 || $codec === '' || $codec === 'unknown') {
            throw new \UnexpectedValueException('Audio probe requires an identified container, codec and absolute stream index.');
        }
    }

    /**
     * The playing length of the audio in seconds: the selected stream's duration, else the container's
     * duration minus its start time, or null when neither is positive.
     */
    public function length(): ?float
    {
        if ($this->duration !== null && $this->duration > 0) {
            return $this->duration;
        }
        if ($this->containerDuration === null) {
            return null;
        }
        $span = $this->containerDuration - ($this->containerStartTime ?? 0.0);

        return $span > 0 ? $span : null;
    }

    /**
     * Whether FFprobe guessed the length from the bit rate of the first frames, as it does for an MP3 file without a
     * length header. The header of today's encoders also names their delay, which moves the first packet past zero. An
     * older header without the delay states a right length, and counting the packets gives the same.
     */
    public function lengthIsEstimated(): bool
    {
        return $this->containerFormat === 'mp3' && $this->codec === 'mp3' && $this->containerStartTime === 0.0;
    }

    /**
     * @param array<string, mixed> $raw
     * @param int $mp3Packets the packets of an MP3 stream when they were counted, which give its exact length
     */
    public static function fromProbeOutput(array $raw, int $mp3Packets = 0): self
    {
        $selected = null;
        foreach ($raw['streams'] ?? [] as $stream) {
            if (($stream['codec_type'] ?? null) !== 'audio') {
                continue;
            }
            if ($selected === null || (!empty($stream['disposition']['default']) && empty($selected['disposition']['default']))) {
                $selected = $stream;
            }
        }
        $index = $selected['index'] ?? null;
        if (!is_int($index)) {
            throw new \UnexpectedValueException('Audio probe did not identify an absolute audio stream index.');
        }
        $positive = static fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        $format = $raw['format'] ?? [];
        $sampleRate = $positive($selected['sample_rate'] ?? null);
        $duration = $mp3Packets > 0 && $sampleRate !== null
            ? $mp3Packets * ($sampleRate >= self::MPEG_1_LOWEST_RATE ? 1152 : 576) / $sampleRate
            : self::positiveSeconds($selected['duration'] ?? null);

        return new self(
            (string) ($format['format_name'] ?? ''),
            $index,
            (string) ($selected['codec_name'] ?? ''),
            $positive($selected['channels'] ?? null),
            $sampleRate,
            $positive($selected['bit_rate'] ?? null),
            $duration,
            self::positiveSeconds($format['duration'] ?? null),
            is_numeric($format['start_time'] ?? null) ? (float) $format['start_time'] : null,
            ProbedChapters::normalize($raw['chapters'] ?? [], 0.0, $duration ?? 0.0),
        );
    }

    private static function positiveSeconds(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }
}
