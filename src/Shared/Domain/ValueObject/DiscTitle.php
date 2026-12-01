<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

use InvalidArgumentException;

/**
 * One playable title of a video disc: a DVD-Video title number or a Blu-ray playlist number.
 * The key is the identity the disc metadata reader reports, `dvd:title:N` or `bluray:playlist:NNNNN`.
 */
final readonly class DiscTitle
{
    private const int MAX_NUMBER = 99999;

    public function __construct(
        public DiscFormat $format,
        public int $number,
    ) {
        $lowest = $format === DiscFormat::Dvd ? 1 : 0;
        if ($number < $lowest || $number > self::MAX_NUMBER) {
            throw new InvalidArgumentException('A disc title number is out of range.');
        }
    }

    public static function fromKey(string $key): self
    {
        return match (true) {
            preg_match('/^dvd:title:([1-9]\d{0,4})$/D', $key, $match) === 1 => new self(DiscFormat::Dvd, (int) $match[1]),
            preg_match('/^bluray:playlist:(\d{5})$/D', $key, $match) === 1 => new self(DiscFormat::Bluray, (int) $match[1]),
            default => throw new InvalidArgumentException('A disc title key is malformed.'),
        };
    }

    public function key(): string
    {
        return match ($this->format) {
            DiscFormat::Dvd => 'dvd:title:' . $this->number,
            DiscFormat::Bluray => sprintf('bluray:playlist:%05d', $this->number),
        };
    }
}
