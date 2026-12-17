<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\Service;

use App\Party\Application\Service\PartyAccountDeparture;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Party\Domain\Repository\SyncedPartySessionRepositoryInterface;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\PartyMemberService;
use App\Party\Infrastructure\PartySessionService;
use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\CommandHandler\InMemoryPartyParticipants;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * An account deletion's steps in the party context, in the order its locks need: the user's rooms,
 * then every party that names the user, then the rows of other contexts the user's DELETE cascades
 * to, are locked before anything is written; the rooms go; the leave turn passes the host role on
 * while the party still names the departing host; only then are the user's items and hosted
 * parties cleared, so the foreign keys' SET NULL finds nothing to update.
 */
final class PartyAccountDepartureTest extends TestCase
{
    /** @var list<string> */
    private array $steps = [];

    public function testADeletionLocksBeforeItWritesAndPassesTheHostRoleBeforeItClearsTheHost(): void
    {
        $turns = new PartyTurns(new DateTimeImmutable('2026-12-15T12:00:00+00:00'));
        [$departing, $member] = [Uuid::v4(), Uuid::v4()];
        $party = SyncedPartySession::create($departing, PartyKind::WatchParty);
        $participants = new InMemoryPartyParticipants();
        $participants->put(PartyParticipant::join($departing, $party->getId(), $turns->now->modify('-20 seconds')));
        $participants->put(PartyParticipant::join($member, $party->getId(), $turns->now->modify('-10 seconds')));
        $sessions = $this->sessions($party);
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $timelines = $turns->timelines(
            new PartySessionService($sessions),
            new PartyMemberService($participants),
            $transaction,
            $this->createStub(EventDispatcherInterface::class),
            new PartySettings()->hosting(),
        );
        $departure = new PartyAccountDeparture($sessions, $this->items(), $timelines, $this->rooms(PartyRoom::open($departing, 'Movie night')), [$this->cascade('transcode'), $this->cascade('activity')]);

        $departure->depart($departing, AccountDepartureReason::AccountDeleted);

        self::assertSame([
            'lock the room',
            'lock the parties',
            'lock the transcode rows',
            'lock the activity rows',
            'delete the room',
            'find the live parties',
            'turn on a party hosted by the departing user',
            'save a party hosted by the staying member',
            'clear the items\' adder',
            'clear the host',
        ], $this->steps);
        self::assertSame(LeaveReason::AccountDeleted, $participants->stored($departing, $party->getId())?->getLeaveReason());
    }

    private function record(string $step): void
    {
        $this->steps[] = $step;
    }

    /** The one party, read as a copy and saved as one; its host is cleared as the SQL statement clears it. */
    private function sessions(SyncedPartySession $party): SyncedPartySessionRepositoryInterface
    {
        $host = static fn (SyncedPartySession $session): string => match ($session->getHostUserId()?->toString()) {
            null => 'nobody',
            $party->getHostUserId()?->toString() => 'the departing user',
            default => 'the staying member',
        };

        return new class ($party, $this->record(...), $host) implements SyncedPartySessionRepositoryInterface {
            private SyncedPartySession $stored;

            /**
             * @param \Closure(string): void               $record
             * @param \Closure(SyncedPartySession): string $host
             */
            public function __construct(
                SyncedPartySession $party,
                private readonly \Closure $record,
                private readonly \Closure $host,
            ) {
                $this->stored = self::copy($party);
            }

            public function save(SyncedPartySession $session): void
            {
                ($this->record)('save a party hosted by ' . ($this->host)($session));
                $this->stored = self::copy($session);
            }

            public function persist(SyncedPartySession $session): void
            {
                $this->save($session);
            }

            public function flush(): void
            {
            }

            public function findByUuid(Uuid $uuid): ?SyncedPartySession
            {
                return $this->stored->getId()->equals($uuid) ? self::copy($this->stored) : null;
            }

            public function findFreshByUuid(Uuid $uuid): ?SyncedPartySession
            {
                return $this->findByUuid($uuid);
            }

            public function lockByUuid(Uuid $uuid): ?SyncedPartySession
            {
                ($this->record)('turn on a party hosted by ' . ($this->host)($this->stored));

                return $this->findByUuid($uuid);
            }

            public function findByPublicId(PublicId $publicId): ?SyncedPartySession
            {
                return null;
            }

            public function lockCreations(): void
            {
            }

            public function findRunningInRoom(Uuid $roomId): ?SyncedPartySession
            {
                return null;
            }

            public function countRunning(): int
            {
                return 1;
            }

            public function findRunning(): array
            {
                return [];
            }

            public function findActiveSessionsForMember(Uuid $userId): array
            {
                ($this->record)('find the live parties');

                return [self::copy($this->stored)];
            }

            public function delete(SyncedPartySession $session): void
            {
            }

            public function lockPartiesOf(Uuid $userId): void
            {
                ($this->record)('lock the parties');
            }

            public function clearHost(Uuid $userId): void
            {
                ($this->record)('clear the host');
                if ($this->stored->isHostedBy($userId)) {
                    $this->stored->releaseHost();
                }
            }

            public function purgeEnded(int $days, int $limit): int
            {
                return 0;
            }

            private static function copy(SyncedPartySession $session): SyncedPartySession
            {
                return SyncedPartySession::reconstitute(clone $session->getState());
            }
        };
    }

    private function items(): PartyItemRepositoryInterface
    {
        return new class ($this->record(...)) implements PartyItemRepositoryInterface {
            /** @param \Closure(string): void $record */
            public function __construct(
                private readonly \Closure $record,
            ) {
            }

            public function save(PartyItem $item): void
            {
            }

            public function remove(PartyItem $item): void
            {
            }

            public function findBySession(Uuid $sessionId): array
            {
                return [];
            }

            public function clearAdder(Uuid $userId): void
            {
                ($this->record)('clear the items\' adder');
            }
        };
    }

    private function cascade(string $rows): AccountDeletionCascadeLockInterface
    {
        return new class ($rows, $this->record(...)) implements AccountDeletionCascadeLockInterface {
            /** @param \Closure(string): void $record */
            public function __construct(
                private readonly string $rows,
                private readonly \Closure $record,
            ) {
            }

            public function lockFor(Uuid $userId): void
            {
                ($this->record)('lock the ' . $this->rows . ' rows');
            }
        };
    }

    private function rooms(PartyRoom $room): PartyRoomRepositoryInterface
    {
        return new class ($room, $this->record(...)) implements PartyRoomRepositoryInterface {
            /** @param \Closure(string): void $record */
            public function __construct(
                private readonly PartyRoom $room,
                private readonly \Closure $record,
            ) {
            }

            public function save(PartyRoom $room): void
            {
            }

            public function findByUuid(Uuid $uuid): ?PartyRoom
            {
                return null;
            }

            public function findByPublicId(PublicId $publicId): ?PartyRoom
            {
                return null;
            }

            public function findByOwner(Uuid $ownerUserId): array
            {
                return [$this->room];
            }

            public function lock(Uuid $uuid): PartyRoom
            {
                ($this->record)('lock the room');

                return $this->room;
            }

            public function delete(PartyRoom $room): void
            {
                ($this->record)('delete the room');
            }
        };
    }
}
