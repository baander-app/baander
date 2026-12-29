<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use InvalidArgumentException;

/**
 * A difference hash of a cover: 256 bits, each telling whether a cell of a 16 by 16 grid is brighter
 * than its right neighbour. Two files made from one issue differ in few bits, whatever their
 * resolution and compression.
 */
final readonly class CoverFingerprint
{
    public const int COLUMNS = 17;
    public const int ROWS = 16;

    /**
     * Measured on 55 files of 20 titles with nine issues in two copies each, drawn 1,200 pixels wide:
     * copies differ in 0 to 7 bits, and different issues of one title in 80 or more.
     */
    private const int SAME_COVER_BITS = 48;

    private function __construct(private string $hex)
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $hex) !== 1) {
            throw new InvalidArgumentException('A cover fingerprint has 64 hexadecimal digits.');
        }
    }

    public static function fromString(string $hex): self
    {
        return new self($hex);
    }

    /** @param list<int> $brightness of the cells row by row, ROWS rows of COLUMNS cells */
    public static function fromBrightness(array $brightness): self
    {
        if (count($brightness) !== self::ROWS * self::COLUMNS) {
            throw new InvalidArgumentException('A cover fingerprint is made of 16 rows of 17 cells.');
        }
        $bits = '';
        foreach ($brightness as $index => $cell) {
            if ($index % self::COLUMNS < self::COLUMNS - 1) {
                $bits .= $cell > $brightness[$index + 1] ? '1' : '0';
            }
        }

        $digits = array_map(static fn (string $nibble): string => dechex((int) bindec($nibble)), str_split($bits, 4));

        return new self(implode('', $digits));
    }

    public function shows(self $other): bool
    {
        return $this->distance($other) <= self::SAME_COVER_BITS;
    }

    public function distance(self $other): int
    {
        return (hex2bin($this->hex) ^ hex2bin($other->hex))
            |> bin2hex(...)
            |> str_split(...)
            |> (static fn (array $digits): array => array_map(
                static fn (string $digit): int => substr_count(decbin((int) hexdec($digit)), '1'),
                $digits,
            ))
            |> array_sum(...);
    }

    public function toString(): string
    {
        return $this->hex;
    }
}
