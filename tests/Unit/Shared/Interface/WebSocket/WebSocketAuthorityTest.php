<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\WebSocket;

use App\Shared\Interface\WebSocket\WebSocketAuthority;
use PHPUnit\Framework\TestCase;

final class WebSocketAuthorityTest extends TestCase
{
    public function testCompanionConnectionsOnlyReachCompanionPlaybackMessages(): void
    {
        $authority = new WebSocketAuthority(['companion']);
        foreach (['ping', 'session.endpoint', 'session.ack', 'session.observe', 'session.snapshot', 'session.control'] as $type) {
            self::assertTrue($authority->allows($type), $type);
        }
        foreach (['session.transfer', 'session.reconcile', 'live.subscribe', 'party.join', 'disc_menu.watch'] as $type) {
            self::assertFalse($authority->allows($type), $type);
        }
        self::assertTrue((new WebSocketAuthority(null))->allows('session.transfer'));
    }
}
