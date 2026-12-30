<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Parser;

/** Walks the atoms of an open MP4 file. A budget of atoms ends the walk in a damaged file. */
final class Mp4Atoms
{
    private const int MAX_ATOMS = 100000;

    private int $remaining = self::MAX_ATOMS;

    /** @param resource $handle */
    public function __construct(private readonly mixed $handle)
    {
    }

    /**
     * @return \Generator<int, array{type: string, start: int, end: int}>
     */
    public function between(int $start, int $end): \Generator
    {
        while ($end - $start >= 8 && $this->remaining-- > 0) {
            $header = $this->read($start, 8);
            if (strlen($header) !== 8) {
                return;
            }
            $size = self::uint32($header, 0);
            $headerSize = 8;
            if ($size === 1) {
                $extended = $this->read($start + 8, 8);
                if (strlen($extended) !== 8) {
                    return;
                }
                $high = self::uint32($extended, 0);
                $low = self::uint32($extended, 4);
                if ($high > 0x7FFFFFFF) {
                    return;
                }
                $size = ($high << 32) | $low;
                $headerSize = 16;
            } elseif ($size === 0) {
                $size = $end - $start;
            }
            if ($size < $headerSize || $size > $end - $start) {
                return;
            }

            yield ['type' => substr($header, 4, 4), 'start' => $start + $headerSize, 'end' => $start + $size];
            $start += $size;
        }
    }

    /**
     * The first atom on a path of types below another one.
     *
     * @param array{type: string, start: int, end: int} $atom
     *
     * @return array{type: string, start: int, end: int}|null
     */
    public function find(array $atom, string ...$path): ?array
    {
        foreach ($path as $type) {
            $atom = array_find(iterator_to_array($this->between($atom['start'], $atom['end']), false), static fn (array $child): bool => $child['type'] === $type);
            if ($atom === null) {
                return null;
            }
        }

        return $atom;
    }

    public function read(int $offset, int $length): string
    {
        if ($length <= 0 || fseek($this->handle, $offset) !== 0) {
            return '';
        }
        $data = stream_get_contents($this->handle, $length);

        return $data === false ? '' : $data;
    }

    public static function uint32(string $data, int $offset): int
    {
        return unpack('N', substr($data, $offset, 4))[1];
    }
}
