<?php

declare(strict_types=1);

namespace App\Tests\Unit\Discovery\Application\CommandHandler;

use App\Discovery\Application\Command\CompletePairingCommand;
use App\Discovery\Application\CommandHandler\CompletePairingHandler;
use App\Discovery\Application\Port\DiscoveryPortInterface;
use App\Discovery\Domain\Event\PairingCompleted;
use App\Discovery\Domain\Model\PairingSession;
use App\Discovery\Domain\Model\PairingSessionState;
use App\Discovery\Domain\ValueObject\AuthenticationMethod;
use App\Discovery\Domain\ValueObject\PairingCode;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class CompletePairingHandlerTest extends TestCase
{
    private bool $active = false;
    /** The session as the locking read returns it */
    private ?PairingSession $locked = null;
    /** @var list<string> each code the locking read was asked for, with where it ran */
    private array $locks = [];
    /** @var list<array{PairingSession, bool}> each session the port completed, and whether it ran inside the transaction */
    private array $completions = [];
    /** @var list<array{object, bool}> each dispatched event, and whether it was dispatched inside the transaction */
    private array $events = [];

    public function testCompletesTheLockedSessionAndDispatchesItsEventInTheTransaction(): void
    {
        $serverPublicId = new PublicId();
        $this->locked = $this->createPendingSession($serverPublicId);

        $result = ($this->handler())(new CompletePairingCommand($this->locked->getPairingCode()->toString(), $serverPublicId));

        $this->assertSame($this->locked, $result);
        $this->assertTrue($result->isCompleted());
        $this->assertSame([[$this->locked, true]], $this->completions);
        $this->assertCount(1, $this->events);
        $this->assertInstanceOf(PairingCompleted::class, $this->events[0][0]);
        $this->assertSame($this->locked->getId(), $this->events[0][0]->getPairingId());
        $this->assertTrue($this->events[0][1], 'The event is dispatched inside the completing transaction.');
        $this->assertSame([$this->locked->getPairingCode()->toString() . ' in transaction'], $this->locks);
    }

    /** A session completed while the lock waited answers as a repeat. */
    public function testReturnsAlreadyCompletedSessionWithoutDispatching(): void
    {
        $serverPublicId = new PublicId();
        $this->locked = $this->createPendingSession($serverPublicId);
        $this->locked->complete();

        $result = ($this->handler())(new CompletePairingCommand($this->locked->getPairingCode()->toString(), $serverPublicId));

        $this->assertSame($this->locked, $result);
        $this->assertSame([], $this->completions);
        $this->assertSame([], $this->events);
    }

    public function testRefusesCompletedSessionForAnotherServer(): void
    {
        $this->locked = $this->createPendingSession(new PublicId());
        $this->locked->complete();

        $this->assertRefusedWithoutCompleting(new CompletePairingCommand($this->locked->getPairingCode()->toString(), new PublicId()));
    }

    /** Expiry is checked before completion, so a completed session past its expiry is refused. */
    public function testRefusesCompletedSessionPastItsExpiry(): void
    {
        $this->locked = $this->createExpiredSession(new PublicId(), completedAt: new DateTimeImmutable('-5 minutes'));

        $this->assertRefusedWithoutCompleting(new CompletePairingCommand($this->locked->getPairingCode()->toString(), $this->locked->getServerPublicId()));
    }

    /** No session has the code, also when it was deleted while the lock waited. */
    public function testThrowsWhenSessionNotFound(): void
    {
        $this->assertRefusedWithoutCompleting(new CompletePairingCommand('BCDF-GHJK', new PublicId()));
    }

    /** An expired session, also one that expired while the lock waited, is refused and never completed. */
    public function testThrowsWhenSessionExpired(): void
    {
        $this->locked = $this->createExpiredSession(new PublicId());

        $this->assertRefusedWithoutCompleting(new CompletePairingCommand($this->locked->getPairingCode()->toString(), $this->locked->getServerPublicId()));
    }

    public function testThrowsWhenSessionBelongsToDifferentServer(): void
    {
        $this->locked = $this->createPendingSession(new PublicId());

        $this->assertRefusedWithoutCompleting(new CompletePairingCommand($this->locked->getPairingCode()->toString(), new PublicId()));
    }

    public function testRefusesACodeOutsideThePairingCodeFormatWithoutALookup(): void
    {
        $this->assertRefusedWithoutCompleting(new CompletePairingCommand('AEIO-UAEI', new PublicId()));
        $this->assertSame([], $this->locks);
    }

    /** An unknown, expired or foreign code is refused alike, so the refusal tells nothing about the code. */
    private function assertRefusedWithoutCompleting(CompletePairingCommand $command): void
    {
        try {
            ($this->handler())($command);
            $this->fail('The code must be refused.');
        } catch (NotFoundException $exception) {
            $this->assertSame('Pairing code not found or expired.', $exception->getMessage());
        }

        $this->assertSame([], $this->completions);
        $this->assertSame([], $this->events);
    }

    private function handler(): CompletePairingHandler
    {
        $port = $this->createStub(DiscoveryPortInterface::class);
        $port->method('lockByPairingCode')->willReturnCallback(function (string $code): ?PairingSession {
            $this->locks[] = $code . ($this->active ? ' in transaction' : ' outside a transaction');

            return $this->locked?->getPairingCode()->toString() === $code ? $this->locked : null;
        });
        $port->method('completePairing')->willReturnCallback(function (PairingSession $session): void {
            $session->complete();
            $this->completions[] = [$session, $this->active];
        });
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->events[] = [$event, $this->active];

            return $event;
        });
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->active = true;
            try {
                return $operation();
            } finally {
                $this->active = false;
            }
        });

        return new CompletePairingHandler($port, $dispatcher, $transaction);
    }

    private function createPendingSession(PublicId $serverPublicId): PairingSession
    {
        return PairingSession::create(
            serverId: Uuid::v4(),
            serverPublicId: $serverPublicId,
            serverUrl: 'https://music.baander.app',
            serverName: 'Home Server',
            method: AuthenticationMethod::QrCode,
        );
    }

    private function createExpiredSession(PublicId $serverPublicId, ?DateTimeImmutable $completedAt = null): PairingSession
    {
        return PairingSession::reconstitute(new PairingSessionState(
            id: Uuid::v4(),
            publicId: new PublicId(),
            serverId: Uuid::v4(),
            serverPublicId: $serverPublicId,
            serverUrl: 'https://music.baander.app',
            serverName: 'Home Server',
            pairingCode: PairingCode::fromString('BCDF-GHJK'),
            method: AuthenticationMethod::QrCode,
            expiresAt: new DateTimeImmutable('-1 minute'),
            createdAt: new DateTimeImmutable('-10 minutes'),
            completedAt: $completedAt,
        ));
    }
}
