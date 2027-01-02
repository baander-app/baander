<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\Controller;

use App\Tests\Fixtures\Swoole\CoroutineProbe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid as SymfonyUuid;

/** Real sockets on a Swoole server whose lookups let the worker go on. */
final class WebSocketTurnsTest extends TestCase
{
    public function testASocketIsServedInTurnWithoutHoldingUpOthersAndLeavesNoRegistrationBehind(): void
    {
        $probe = CoroutineProbe::create([dirname(__DIR__, 4) . '/Fixtures/Swoole/websocket-turns.php']);
        $probe->setTimeout(30);
        $probe->run();

        self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());
        $answer = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue(SymfonyUuid::isValid($answer['refusal']['requestId'] ?? ''), 'The refusal names the request.');
        unset($answer['refusal']['requestId']);
        self::assertSame(
            [
                'member' => ['connected', 'pong'],
                'memberWaited' => false,
                'companion' => ['connected', 'error', 'pong'],
                'refusal' => ['type' => 'error', 'message' => 'Too many messages are waiting', 'reason' => 'rate_limited'],
                'handledBehindIt' => ['error' => 1, 'pong' => 32],
                'registeredAfterTheClose' => 0,
                'handledBeforeTheClose' => 2,
                'handledOfAnEndedSession' => 1,
                'closeOfAFailedOpening' => 1011,
                'registeredAfterAClosedUpgrade' => 0,
                'taken' => ['beyond the bound' => false, 'handled' => true, 'waiting' => true],
            ],
            $answer,
        );
    }
}
