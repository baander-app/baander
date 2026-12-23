<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** Sizes computed as floats, whose cast to int is undefined above PHP_INT_MAX. */
final class ByteCount
{
    public static function saturated(float $bytes): int
    {
        return $bytes >= PHP_INT_MAX ? PHP_INT_MAX : (int) $bytes;
    }
}
