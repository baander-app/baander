<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

use InvalidArgumentException;

/** How fast a book plays, kept in hundredths of its own pace, so that each step is a whole number. */
final readonly class ListeningSpeed
{
    public const int MIN = 50;
    public const int MAX = 300;
    public const int STEP = 5;

    /** @throws InvalidArgumentException */
    public function __construct(public int $hundredths)
    {
        if ($hundredths < self::MIN || $hundredths > self::MAX || $hundredths % self::STEP !== 0) {
            throw new InvalidArgumentException('The speed must be 0.5 to 3 in steps of 0.05.');
        }
    }

    /** @throws InvalidArgumentException */
    public static function ofFactor(float $factor): self
    {
        $hundredths = round($factor * 100);

        // Clients compute with single precision, which puts 2.95 a ten-millionth beside its step.
        return abs($factor * 100 - $hundredths) < 0.001 && $hundredths <= self::MAX
            ? new self((int) $hundredths)
            : throw new InvalidArgumentException('The speed must be 0.5 to 3 in steps of 0.05.');
    }

    public function factor(): float
    {
        return $this->hundredths / 100;
    }
}
