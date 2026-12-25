<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Packaging;

use App\Transcode\Application\DTO\MediaTrack;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PublishedTrack
{
    /** Longer than the two frames of an AAC encoder's lead-in at 44.1 kHz, and too short to hear. */
    private const float AUDIO_REMAINDER_SECONDS = 0.05;

    /**
     * @param list<PublishedSegment> $segments
     * @param array<string,string> $representationAttributes
     * @param array<string,string> $adaptationAttributes
     */
    public function __construct(
        public MediaTrack $kind,
        public string $representationId,
        public string $codec,
        public int $timescale,
        public int $presentationTimeOffset,
        public string $initFile,
        public array $segments,
        public array $representationAttributes,
        public array $adaptationAttributes,
    ) {}

    /**
     * The average rate in bits per second that the encoder was given, which FFmpeg's DASH muxer writes
     * as the representation's bandwidth; null where it wrote none.
     */
    public function encodedBitrate(): ?int
    {
        $bandwidth = (int) ($this->representationAttributes['bandwidth'] ?? 0);

        return $bandwidth > 0 ? $bandwidth : null;
    }

    /**
     * The segments an HLS playlist lists. A finished audio track whose length is a multiple of the
     * segment duration can end in a segment of its own for the encoder's lead-in, which lies past the
     * end of the video. A browser buffers none of it, and hls.js, which ends a stream once the last
     * listed segment has reached its buffer, would leave the film waiting at its end.
     *
     * @return list<PublishedSegment>
     */
    public function listedSegments(bool $complete): array
    {
        $last = $this->segments[array_key_last($this->segments)] ?? null;
        $remainder = $complete
            && $this->kind === MediaTrack::Audio
            && count($this->segments) > 1
            && $last->duration < self::AUDIO_REMAINDER_SECONDS * $this->timescale;

        return $remainder ? array_slice($this->segments, 0, -1) : $this->segments;
    }

    public function covers(float $position): bool
    {
        $ticks = $this->ticks($position);
        foreach ($this->segments as $segment) {
            if ($ticks >= $segment->start && $ticks < $segment->start + $segment->duration) {
                return true;
            }
        }
        return false;
    }

    public function coversWithLeadIn(float $position, float $leadIn): bool
    {
        $ticks = $this->ticks($position);
        $first = $this->segments[0] ?? null;
        if ($first !== null && $first->start > $ticks && $first->start - $ticks < $leadIn * $this->timescale) {
            return true;
        }
        return $this->covers($position);
    }

    public function endsAt(float $position): bool
    {
        $last = $this->segments[array_key_last($this->segments)] ?? null;
        return $last !== null && $this->ticks($position) === $last->start + $last->duration;
    }

    public function end(): float
    {
        $last = $this->segments[array_key_last($this->segments)] ?? null;
        return $last === null ? 0.0 : ($last->start + $last->duration - $this->presentationTimeOffset) / $this->timescale;
    }

    /**
     * The cursor in whole ticks. A browser seeks in whole microseconds, and half a tick spans at least
     * half a microsecond up to 1 MHz, so a cursor a float step below a segment's end, such as
     * 25.0 - 16.667, lands in the segment after it, as the browser's seek does.
     */
    private function ticks(float $position): int
    {
        return (int) round($position * $this->timescale) + $this->presentationTimeOffset;
    }
}
