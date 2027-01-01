<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\Controller;

use App\Tests\Fixtures\Swoole\CoroutineProbe;
use PHPUnit\Framework\TestCase;

/** Real sockets on a Swoole server whose lookups let the worker go on. */
final class WebSocketTurnsTest extends TestCase
{
    public function testTheFramesOfASocketAreHandledInTurnAndNoOtherSocketWaitsForThem(): void
    {
        $probe = CoroutineProbe::create([dirname(__DIR__, 4) . '/Fixtures/Swoole/websocket-turns.php']);
        $probe->setTimeout(30);
        $probe->run();

        self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());
        self::assertSame(
            [
                'member' => ['connected', 'pong'],
                'memberWaited' => false,
                'companion' => ['connected', 'error', 'pong'],
                'taken' => ['beyond the bound' => false, 'handled' => true, 'waiting' => true],
            ],
            json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR),
        );
    }
}
