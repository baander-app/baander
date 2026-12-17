<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use InvalidArgumentException;

/**
 * A source's video as its groups of pictures: where each starts, the frames it presents and the
 * bytes its packets hold, from one demux-only pass. A group runs from a keyframe to the next
 * keyframe in presentation order.
 */
final readonly class SourceVideoIndex
{
    /**
     * @param non-empty-list<array{start: int, frames: int, bytes: int}> $groups in presentation order; each
     *        starts at its keyframe's presentation time, in microseconds from the source's start
     * @param int $bytes the bytes of every video packet, those before the first keyframe among them
     * @param int $end the last frame's presentation time, in microseconds from the source's start
     */
    public function __construct(
        public array $groups,
        public int $bytes,
        public int $end,
    ) {
        $previous = -1;
        foreach ($groups as $group) {
            if ($group['start'] <= $previous || $group['frames'] < 1 || $group['bytes'] < 0) {
                throw new InvalidArgumentException('Groups of pictures start in order and hold frames.');
            }
            $previous = $group['start'];
        }
        if ($end < $previous || $bytes < 0) {
            throw new InvalidArgumentException('The video ends after its last group starts.');
        }
    }

    /** The video's length from its first keyframe to its last frame, in microseconds. */
    public function length(): int
    {
        return $this->end - $this->groups[0]['start'];
    }

    /** @return list<int> the keyframes' presentation times */
    public function keyframes(): array
    {
        return array_column($this->groups, 'start');
    }

    /** @return array{groups: list<array{start: int, frames: int, bytes: int}>, bytes: int, end: int} */
    public function jsonSerialize(): array
    {
        return ['groups' => $this->groups, 'bytes' => $this->bytes, 'end' => $this->end];
    }

    /**
     * @param array<mixed> $data
     *
     * @throws InvalidArgumentException when the data is not an index
     */
    public static function fromArray(array $data): self
    {
        $groups = $data['groups'] ?? null;
        if (!is_array($groups) || $groups === [] || !array_is_list($groups) || !is_int($data['bytes'] ?? null) || !is_int($data['end'] ?? null)) {
            throw new InvalidArgumentException('Not a source video index.');
        }
        $read = [];
        foreach ($groups as $group) {
            if (!is_array($group) || !is_int($group['start'] ?? null) || !is_int($group['frames'] ?? null) || !is_int($group['bytes'] ?? null)) {
                throw new InvalidArgumentException('Not a group of pictures.');
            }
            $read[] = ['start' => $group['start'], 'frames' => $group['frames'], 'bytes' => $group['bytes']];
        }

        return new self($read, $data['bytes'], $data['end']);
    }
}
