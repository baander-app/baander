<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\Service;

use App\Party\Application\DTO\PartyPlaybackCoverage;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\PartyTranscodePlayback;
use App\Transcode\Application\Port\PartyTranscodeSessionPort;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Service\PartyTranscodeSlots;
use App\Transcode\Application\Service\TranscodePlaybackControl;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Ending a departed user's party playbacks after the change that took them out has committed: each
 * party is ended on its own, so one whose reads fail leaves the user's other parties to end.
 */
final class PartyTranscodeSlotsTest extends TestCase
{
    public function testAPartyWhoseCoverageCannotBeReadIsLoggedAndTheUsersNextPartyStillEnds(): void
    {
        $user = Uuid::generate();
        [$failing, $next] = [Uuid::generate(), Uuid::generate()];
        $session = Uuid::generate();

        $store = $this->createStub(PartyTranscodeSessionPort::class);
        $store->method('partiesOf')->willReturn([$failing, $next]);
        $store->method('playbacks')->willReturnCallback(static fn (Uuid $party): array => $party->equals($next)
            ? [new PartyTranscodePlayback($session, $user, 'player', Uuid::generate())]
            : []);
        $parties = $this->createStub(PartyPlaybackGrantPortInterface::class);
        $parties->method('coverage')->willReturnCallback(static fn (Uuid $party): PartyPlaybackCoverage => $party->equals($failing)
            ? throw new \RuntimeException('The party could not be read.')
            : PartyPlaybackCoverage::none());

        // The cancel looks the session up first; a session it does not find ends as a no-op.
        $cancelled = [];
        $sessions = $this->createStub(TranscodeSessionPortInterface::class);
        $sessions->method('findByUuid')->willReturnCallback(static function (Uuid $id) use (&$cancelled): null {
            $cancelled[] = $id->toString();

            return null;
        });
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $playback = new TranscodePlaybackControl(
            $sessions,
            $this->createStub(TranscodeExecutionOwnershipPort::class),
            $transaction,
            $this->createStub(TranscodeJobPortInterface::class),
        );
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $message, $context];
            }
        };

        new PartyTranscodeSlots($store, $parties, $playback, $logger)->endUngrantedOf($user);

        self::assertSame([$session->toString()], $cancelled, 'The next party\'s playback is cancelled.');
        self::assertCount(1, $logger->records);
        self::assertSame($failing->toString(), $logger->records[0][1]['party'] ?? null);
    }
}
