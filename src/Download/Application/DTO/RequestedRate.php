<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\RateMode;
use InvalidArgumentException;

/** The rate a request or a preset names, within what its mode can mean. */
final class RequestedRate
{
    /** The RateMode values, as an API schema lists them. */
    public const array MODES = ['quality', 'bitrate', 'size'];

    /** The quality mode's levels run from 1, the lowest, to this one. */
    public const int QUALITY_LEVELS = 5;

    /** The highest average bitrate, in bits per second. */
    public const int HIGHEST_BITRATE = 1_000_000_000;

    /** The largest target size, in bytes. */
    public const int LARGEST_SIZE = 1024 ** 4;

    /** @throws InvalidArgumentException when no mode has the name, or the value is above the mode's highest */
    public static function mode(string $name, int $value): RateMode
    {
        $mode = RateMode::tryFrom($name) ?? throw new InvalidArgumentException(sprintf('No rate mode is named "%s".', $name));
        $refusal = match (true) {
            $mode === RateMode::Quality && $value > self::QUALITY_LEVELS => sprintf('A quality level is from 1 to %d.', self::QUALITY_LEVELS),
            $mode === RateMode::Bitrate && $value > self::HIGHEST_BITRATE => sprintf('An average bitrate is at most %d bits per second.', self::HIGHEST_BITRATE),
            $mode === RateMode::Size && $value > self::LARGEST_SIZE => sprintf('A target size is at most %d bytes.', self::LARGEST_SIZE),
            default => null,
        };

        return $refusal === null ? $mode : throw new InvalidArgumentException($refusal);
    }
}
