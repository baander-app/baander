<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Pushes a player's disc menu session to its WebSocket connection whenever the session changes,
 * as `disc_menu.state` frames carrying the session resource. Lives in the web server worker
 * that owns the connection.
 */
interface DiscMenuPushInterface
{
    /**
     * Starts pushing the session to the connection and pushes its current state at once. False,
     * with nothing pushed, for a malformed identifier or a session that is unknown or belongs
     * to another owner or playback client.
     */
    public function watch(int $connectionId, Uuid $ownerId, string $sessionId, string $clientId): bool;

    /** Stops pushing one session, or every session when none is named, to the connection. */
    public function unwatch(int $connectionId, ?string $sessionId = null): void;
}
