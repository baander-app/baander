<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Whether playback clients have gone. A browser tab registers its playback destination under an
 * endpoint identity, and the same identity names the media streams the tab requests; each page of
 * the tab holds a registration that it renews while it lives.
 */
interface PlaybackClientPresenceInterface
{
    /**
     * The given clients that have gone, in one read. A client has gone when its endpoint identity
     * names one of its owner's playback destinations and none of that destination's registrations
     * has been available for at least `$absentSeconds`. An identity that names no destination of
     * the owner has no presence to judge, and is not gone.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, array{Uuid, string}> $clients each client's owner and endpoint identity, by a key of the caller's
     *
     * @return array<TKey, true> the keys of the clients that have gone
     */
    public function gone(array $clients, int $absentSeconds): array;

    /**
     * The given clients that name no playback destination of their owner. Such a client has no
     * registration to lapse, so callers judge it by the client's own sign of life instead.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, array{Uuid, string}> $clients each client's owner and endpoint identity, by a key of the caller's
     *
     * @return array<TKey, true> the keys of the clients with no destination
     */
    public function unregistered(array $clients): array;
}
