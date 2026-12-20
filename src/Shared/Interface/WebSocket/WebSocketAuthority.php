<?php

declare(strict_types=1);

namespace App\Shared\Interface\WebSocket;

/**
 * What a connection may send, fixed by the access token its handshake redeemed.
 *
 * A first-party token sends every message type. A delegated token sends a type only when its
 * scopes reach the type's HTTP counterparts: playback coordination, transcode positions and disc
 * menus need the `library` scope, and party messages are refused, as the party routes are
 * first-party only. Only a first-party connection's live subscription carries the
 * administration families.
 */
final readonly class WebSocketAuthority
{
    private const string LIBRARY = 'library';

    /** @param list<string>|null $scopes the scopes a delegated token holds; null for a first-party token */
    public function __construct(private ?array $scopes) {}

    public function isFirstParty(): bool
    {
        return $this->scopes === null;
    }

    public function allows(string $type): bool
    {
        if ($this->scopes === null) {
            return true;
        }

        if (in_array('companion', $this->scopes, true)) {
            return in_array($type, ['ping', 'session.endpoint', 'session.ack', 'session.observe', 'session.snapshot', 'session.control'], true);
        }

        return match (true) {
            str_starts_with($type, 'party.') => false,
            str_starts_with($type, 'session.'), $type === 'transcode.position', str_starts_with($type, 'disc_menu.')
                => in_array(self::LIBRARY, $this->scopes, true),
            default => true,
        };
    }
}
