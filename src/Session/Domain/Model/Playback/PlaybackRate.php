<?php

declare(strict_types=1);

namespace App\Session\Domain\Model\Playback;

use InvalidArgumentException;

/** How fast a book or an episode plays, as a multiple of its own pace. Everything else plays at 1. */
final class PlaybackRate
{
    public const float NORMAL = 1.0;
    public const float MIN = 0.5;
    public const float MAX = 3.0;
    /** The steps of 0.05 in one unit, a whole number, so that a step has one float. */
    private const int STEPS = 20;
    /** Players report single precision, which puts 2.95 a ten-millionth beside its step. */
    private const float TOLERANCE = 1e-4;

    public static function fromInput(mixed $rate): float
    {
        $steps = is_int($rate) || is_float($rate) ? $rate * self::STEPS : NAN;
        $step = round($steps);
        if (!is_finite($steps) || abs($steps - $step) > self::TOLERANCE
            || $step < self::MIN * self::STEPS || $step > self::MAX * self::STEPS) {
            throw new InvalidArgumentException('The rate must be 0.5 to 3 in steps of 0.05.');
        }

        return $step / self::STEPS;
    }
}
