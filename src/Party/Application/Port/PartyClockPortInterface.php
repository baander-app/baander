<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use DateTimeImmutable;

/**
 * The database clock the party timeline runs on. Every timeline instant, from anchors to
 * deadlines and leases, is read from it, so web workers and console processes agree on them
 * whatever their own clocks say.
 */
interface PartyClockPortInterface
{
    /** The database's clock_timestamp(): the instant of the call, also inside a long transaction. */
    public function now(): DateTimeImmutable;
}
