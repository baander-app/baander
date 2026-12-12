<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\CommandHandler\CreatePartySessionHandler;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Settings\PartySettingDefinitions;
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
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A party is created in one transaction, and the events leave after the commit. The ports here
 * record what was stored, in order: the session port creates the session the handler asks for.
 * The server's party settings are the production definitions over in-memory stores, and the
 * session port counts the running parties it was told of.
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
    /** The parties that have not ended, as the session port counts them. */
    private int $running = 0;
    private PartySettings $settings;
    private PartyTurns $turns;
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
        $sessions->method('lockCreations')->willReturnCallback(function (): void {
            $this->write('creations locked');
        });
        $sessions->method('countRunning')->willReturnCallback(function (): int {
            $this->write('running counted');

            return $this->running;
        });

        $items = $this->createStub(PartyItemRepositoryInterface::class);
        $items->method('save')->willReturnCallback(function (PartyItem $item): void {
            $this->write('item');
            $this->savedItems[] = PartyItem::reconstitute(clone $item->getState());
        });

        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('join')->willReturnCallback(function (Uuid $userId, Uuid $sessionId, ?DateTimeImmutable $at = null): PartyParticipant {
            $this->write('participation');
            $this->joined[] = [$userId->toString(), $sessionId->toString()];

            return PartyParticipant::join($userId, $sessionId, $at);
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

        $this->settings = new PartySettings();
        $this->turns = new PartyTurns(new DateTimeImmutable('2026-12-12T12:00:00.250000+00:00'));
        $this->handler = new CreatePartySessionHandler(
            $sessions,
            $members,
            $items,
            $events,
            $invitations,
            $transaction,
            $this->settings->limits(),
            $this->settings->hosting(),
            $this->turns->timelines($sessions, $members, $transaction, $events, $this->settings->hosting()),
        );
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
        self::assertEquals($this->turns->now, $this->savedSession->getAnchorAt(), 'The timeline is anchored on the party clock.');
    }

    public function testTheNewPartyFallsDueWhenTheHostsPlayerStopsReporting(): void
    {
        ($this->handler)(new CreatePartySessionCommand(Uuid::v4(), Uuid::v4()));

        // Nothing plays and no state deadline runs: the host's 60 s lease is the first thing due.
        self::assertEquals($this->turns->now->modify('+60 seconds'), $this->savedSession?->getDeadlineAt());
    }

    public function testTheHostTakesPartAndHoldsAnInvitationWrittenWithTheSessionInOneTransaction(): void
    {
        $host = Uuid::v4();

        $session = ($this->handler)(new CreatePartySessionCommand($host, Uuid::v4()));

        $participation = [[$host->toString(), $session->getId()->toString()]];
        self::assertSame($participation, $this->joined);
        self::assertSame($participation, $this->invited);
        // The count follows the creations lock, so it sees every earlier creation committed. The
        // item refers to the stored session, and the session then to the stored item; the session
        // is stored once the host's participation sets when it next falls due.
        self::assertSame(
            ['creations locked', 'running counted', 'session', 'item', 'participation', 'cued session', 'invitation'],
            $this->written,
        );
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

    public function testAPartyIsCreatedWhileOneMorePartyMayRun(): void
    {
        $this->settings->setSystem(PartySettingDefinitions::MAX_CONCURRENT, 3);
        $this->running = 2;

        ($this->handler)(new CreatePartySessionCommand(Uuid::v4(), Uuid::v4()));

        self::assertNotNull($this->createdSession);
        self::assertCount(2, $this->dispatched);
    }

    public function testAtTheConcurrentLimitTheCreationIsRefusedUnderTheLockAndWritesNothing(): void
    {
        $this->settings->setSystem(PartySettingDefinitions::MAX_CONCURRENT, 3);
        $this->running = 3;

        $refused = $this->refusalOf(new CreatePartySessionCommand(Uuid::v4(), Uuid::v4()));

        self::assertSame(PartyRefusal::ConcurrentLimit, $refused->refusal);
        self::assertSame(['reason' => 'party_concurrent_limit'], $refused->details);
        self::assertSame(['creations locked', 'running counted'], $this->written, 'The count is taken under the lock, and nothing follows it.');
        self::assertSame(1, $this->transactions);
        self::assertSame([], $this->dispatched);
    }

    public function testWithPartiesSwitchedOffTheCreationIsRefusedBeforeAnythingIsLockedOrWritten(): void
    {
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);

        $refused = $this->refusalOf(new CreatePartySessionCommand(Uuid::v4(), Uuid::v4()));

        self::assertSame(PartyRefusal::SwitchedOff, $refused->refusal);
        self::assertSame(['reason' => 'parties_switched_off'], $refused->details);
        $this->assertNothingHappened();
    }

    public function testAUserWhoMayNotHostIsRefusedBeforeAnythingIsLockedOrWritten(): void
    {
        $host = Uuid::v4();
        $this->settings->setForUser($host, PartySettingDefinitions::MAY_HOST, false);

        $refused = $this->refusalOf(new CreatePartySessionCommand($host, Uuid::v4()));

        self::assertSame(PartyRefusal::MayNotHost, $refused->refusal);
        self::assertSame(['reason' => 'party_may_not_host'], $refused->details);
        $this->assertNothingHappened();
    }

    public function testAnotherUsersPermissionDoesNotDecideTheHosts(): void
    {
        $host = Uuid::v4();
        $this->settings->setForUser(Uuid::v4(), PartySettingDefinitions::MAY_HOST, false);

        $session = ($this->handler)(new CreatePartySessionCommand($host, Uuid::v4()));

        self::assertTrue($session->isHostedBy($host));
    }

    public function testSwitchedOffPartiesAreReportedBeforeTheHostsPermission(): void
    {
        $host = Uuid::v4();
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);
        $this->settings->setForUser($host, PartySettingDefinitions::MAY_HOST, false);

        self::assertSame(PartyRefusal::SwitchedOff, $this->refusalOf(new CreatePartySessionCommand($host, Uuid::v4()))->refusal);
    }

    public function testTheHostsPermissionIsReportedBeforeTheConcurrentLimit(): void
    {
        $host = Uuid::v4();
        $this->settings->setSystem(PartySettingDefinitions::MAX_CONCURRENT, 1);
        $this->running = 1;
        $this->settings->setForUser($host, PartySettingDefinitions::MAY_HOST, false);

        self::assertSame(PartyRefusal::MayNotHost, $this->refusalOf(new CreatePartySessionCommand($host, Uuid::v4()))->refusal);
    }

    private function refusalOf(CreatePartySessionCommand $command): PartyRefusedException
    {
        try {
            $session = ($this->handler)($command);
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (PartyRefusedException $refused) {
            return $refused;
        }

        self::fail('The creation was not refused; it created party ' . $session->getId()->toString() . '.');
    }

    private function assertNothingHappened(): void
    {
        self::assertSame([], $this->written);
        self::assertSame(0, $this->transactions);
        self::assertSame([], $this->dispatched);
    }

    private function write(string $what): void
    {
        self::assertTrue($this->inTransaction, 'The ' . $what . ' is written inside the transaction.');
        $this->written[] = $what;
    }
}
