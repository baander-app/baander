<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\CommandHandler\CreatePartySessionHandler;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\PartySessionCreated;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A party is created in one transaction, and the events leave after the commit. The ports here
 * record what was stored, in order: the session port creates the session the handler asks for.
 */
final class CreatePartySessionHandlerTest extends TestCase
{
    private bool $inTransaction = false;
    private int $transactions = 0;
    /** @var list<string> what was stored, in order */
    private array $written = [];
    /** @var list<PartyKind> the kind of each session the port was asked to create */
    private array $createdKinds = [];
    /** @var list<int> the member limit of each session the port was asked to create */
    private array $createdLimits = [];
    private ?SyncedPartySession $createdSession = null;
    private ?SyncedPartySession $savedSession = null;
    /** @var list<PartyItem> */
    private array $savedItems = [];
    /** @var list<array{string, string}> the user and session of each participation */
    private array $joined = [];
    /** @var list<array{string, string}> the user and session of each invitation */
    private array $invited = [];
    /** @var list<object> */
    private array $dispatched = [];
    private CreatePartySessionHandler $handler;

    protected function setUp(): void
    {
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('createSession')->willReturnCallback(function (Uuid $host, PartyKind $kind, int $maxMembers = 10): SyncedPartySession {
            $this->write('session');
            $this->createdKinds[] = $kind;
            $this->createdLimits[] = $maxMembers;

            return $this->createdSession = SyncedPartySession::create($host, $kind, $maxMembers);
        });
        $sessions->method('save')->willReturnCallback(function (SyncedPartySession $session): void {
            $this->write('cued session');
            $this->savedSession = SyncedPartySession::reconstitute(clone $session->getState());
        });

        $items = $this->createStub(PartyItemRepositoryInterface::class);
        $items->method('save')->willReturnCallback(function (PartyItem $item): void {
            $this->write('item');
            $this->savedItems[] = PartyItem::reconstitute(clone $item->getState());
        });

        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('join')->willReturnCallback(function (Uuid $userId, Uuid $sessionId): PartyParticipant {
            $this->write('participation');
            $this->joined[] = [$userId->toString(), $sessionId->toString()];

            return PartyParticipant::join($userId, $sessionId);
        });

        $invitations = $this->createStub(PartyInvitationPortInterface::class);
        $invitations->method('invite')->willReturnCallback(function (Uuid $userId, Uuid $sessionId): void {
            $this->write('invitation');
            $this->invited[] = [$userId->toString(), $sessionId->toString()];
        });

        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            ++$this->transactions;
            $this->inTransaction = true;
            try {
                return $operation();
            } finally {
                $this->inTransaction = false;
            }
        });

        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            self::assertFalse($this->inTransaction, 'The events leave after the commit.');
            $this->dispatched[] = $event;

            return $event;
        });

        $this->handler = new CreatePartySessionHandler($sessions, $members, $items, $events, $invitations, $transaction);
    }

    public function testCreatesAWatchPartyWhoseQueueStartsWithTheVideoCuedAsItsCurrentItem(): void
    {
        $host = Uuid::v4();
        $video = Uuid::v4();

        $session = ($this->handler)(new CreatePartySessionCommand($host, $video));

        self::assertSame([PartyKind::WatchParty], $this->createdKinds);
        self::assertSame($this->createdSession, $session);
        self::assertSame(PartyKind::WatchParty, $session->getKind());
        self::assertTrue($session->isHostedBy($host));

        self::assertCount(1, $this->savedItems);
        [$item] = $this->savedItems;
        self::assertTrue($item->getSessionId()->equals($session->getId()));
        self::assertSame(MediaKind::Video, $item->getMediaKind());
        self::assertTrue($item->getMediaId()?->equals($video));
        self::assertSame(0, $item->getPosition());
        self::assertSame(ItemState::Queued, $item->getItemState());
        self::assertTrue($item->getAddedBy()?->equals($host));

        self::assertNotNull($this->savedSession);
        self::assertTrue($this->savedSession->getCurrentItemId()?->equals($item->getId()), 'The stored session plays the first item.');
        self::assertSame(PlaybackState::Stopped, $this->savedSession->getPlaybackState());
        self::assertSame(0.0, $this->savedSession->getAnchorPosition());
    }

    public function testTheHostTakesPartAndHoldsAnInvitationWrittenWithTheSessionInOneTransaction(): void
    {
        $host = Uuid::v4();

        $session = ($this->handler)(new CreatePartySessionCommand($host, Uuid::v4()));

        $participation = [[$host->toString(), $session->getId()->toString()]];
        self::assertSame($participation, $this->joined);
        self::assertSame($participation, $this->invited);
        // The item refers to the stored session, and the session then to the stored item.
        self::assertSame(['session', 'item', 'cued session', 'participation', 'invitation'], $this->written);
        self::assertSame(1, $this->transactions, 'The session, its first item, the participation and the invitation share one transaction.');
    }

    public function testTheEventsNameTheWatchPartyAndItsHostAfterTheCommit(): void
    {
        $host = Uuid::v4();

        $session = ($this->handler)(new CreatePartySessionCommand($host, Uuid::v4()));

        self::assertSame([PartySessionCreated::class, MemberJoined::class], array_map(get_class(...), $this->dispatched));
        [$created, $joined] = $this->dispatched;
        self::assertInstanceOf(PartySessionCreated::class, $created);
        self::assertTrue($created->getSessionId()->equals($session->getId()));
        self::assertTrue($created->getHostUserId()->equals($host));
        self::assertSame(PartyKind::WatchParty, $created->getKind());
        self::assertSame(10, $created->getMaxMembers());
        self::assertInstanceOf(MemberJoined::class, $joined);
        self::assertTrue($joined->getSessionId()->equals($session->getId()));
        self::assertTrue($joined->getUserId()->equals($host));
        self::assertSame(MemberRole::Host->value, $joined->getRole());
    }

    public function testPassesCustomMaxMembersToSessionAndEvent(): void
    {
        ($this->handler)(new CreatePartySessionCommand(Uuid::v4(), Uuid::v4(), 20));

        self::assertSame([20], $this->createdLimits);
        $created = $this->dispatched[0];
        self::assertInstanceOf(PartySessionCreated::class, $created);
        self::assertSame(20, $created->getMaxMembers());
    }

    private function write(string $what): void
    {
        self::assertTrue($this->inTransaction, 'The ' . $what . ' is written inside the transaction.');
        $this->written[] = $what;
    }
}
