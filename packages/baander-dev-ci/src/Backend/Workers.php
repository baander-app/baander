<?php

declare(strict_types=1);

namespace Baander\DevCi\Backend;

/**
 * How many workers a run gets when nobody names a number.
 *
 * Every worker is a process of the ordinary lane and a database lane with a PostgreSQL and a Redis
 * of its own. The lanes run side by side, and the native lane, whose encodes use several
 * processors, runs beside the database lanes.
 */
final class Workers
{
    public const int MOST = 8;
    public const int FEWEST = 2;

    /** From this many workers on, the machine has room for the native lane beside the ordinary one. */
    public const int NATIVE_BESIDE_ORDINARY = 4;

    /** Three workers for eight processors keep the machine busy without running tests into their time limits. */
    private const int PROCESSORS_FOR_THREE = 8;
    private const int BYTES_PER_WORKER = 4 << 30;

    /** A database lane takes about this long to start, so work below it is not worth another one. */
    private const float SECONDS_PER_LANE = 45.0;

    public static function forHost(int $processors, int $memoryBytes): int
    {
        $fitting = min(intdiv(3 * $processors, self::PROCESSORS_FOR_THREE), intdiv($memoryBytes, self::BYTES_PER_WORKER));

        return max(self::FEWEST, min(self::MOST, $fitting));
    }

    /** The database lanes that tests of this many seconds are worth, at least one. */
    public static function lanesFor(float $seconds, int $workers): int
    {
        return max(1, min($workers, (int) ceil($seconds / self::SECONDS_PER_LANE)));
    }
}
