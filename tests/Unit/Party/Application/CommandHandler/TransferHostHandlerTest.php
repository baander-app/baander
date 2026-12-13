<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\TransferHostCommand;
use App\Party\Application\CommandHandler\TransferHostHandler;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A host transfer is a turn on the party: it runs in one transaction that starts by locking the
 * party, and the room hears the new host after the commit. The ports here keep a party of a host,
 * a guest and a guest account in memory: a read hands out a copy, so only what the handler saves
 * is stored. The guest account takes part but never hosts. An outsider is a user who never took
 * part, a former member one who took part and left; nobody has the unknown public ID.
 */
final class TransferHostHandlerTest extends TestCase
{
    private const array USERS = ['host', 'guest', 'visitor', 'outsider', 'former'];

    private ?SyncedPartySession $session = null;
    private InMemoryPartyParticipants $participants;
    /** @var array<string, Uuid> */
    private array $userIds = [];
    /** @var array<string, PublicId> */
    private array $publicIds = [];
    private Uuid $sessionId;
    private bool $inTransaction = false;
    private bool $locked = false;
    /** @var list<object> */
    private array $dispatched = [];
    private PartyTurns $turns;
    private TransferHostHandler $handler;

    protected function setUp(): void
    {
        foreach (self::USERS as $name) {
            $this->userIds[$name] = Uuid::v4();
            $this->publicIds[$name] = new PublicId();
        }
        $this->publicIds['unknown'] = new PublicId();
        $this->session = SyncedPartySession::create($this->userIds['host'], PartyKind::WatchParty);
        $this->sessionId = $this->session->getId();
        $this->participants = new InMemoryPartyParticipants(function (): void {
            self::assertTrue($this->locked, 'Membership is decided under the party\'s lock.');
        });
        foreach (['host', 'guest', 'visitor', 'former'] as $name) {
            $this->participants->put(PartyParticipant::join($this->userIds[$name], $this->sessionId));
        }
        $former = $this->participants->stored($this->userIds['former'], $this->sessionId) ?? self::fail('The former member is not stored.');
        $former->leave(LeaveReason::Left);
        $this->participants->put($former);

        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('lockByUuid')->willReturnCallback(function (Uuid $id): ?SyncedPartySession {
            self::assertTrue($this->inTransaction, 'The party is locked inside the transaction.');
            $this->locked = true;

            return $this->session?->getId()->equals($id) === true
                ? SyncedPartySession::reconstitute(clone $this->session->getState())
                : null;
        });
        $sessions->method('save')->willReturnCallback(function (SyncedPartySession $session): void {
            self::assertTrue($this->locked, 'The party changes under its lock.');
            $this->session = $session;
        });

        $identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $identities->method('userId')->willReturnCallback(function (PublicId $publicId): Uuid {
            foreach (self::USERS as $name) {
                if ($this->publicIds[$name]->equals($publicId)) {
                    return $this->userIds[$name];
                }
            }

            throw new NotFoundException('User not found.');
        });

        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->inTransaction = true;
            try {
                return $operation();
            } finally {
                $this->inTransaction = false;
                $this->locked = false;
            }
        });

        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            self::assertFalse($this->inTransaction, 'The room hears the new host after the commit.');
            $this->dispatched[] = $event;

            return $event;
        });

        $settings = new PartySettings();
        $settings->markGuest($this->userIds['visitor']);
        $this->turns = new PartyTurns(new DateTimeImmutable());
        $this->handler = new TransferHostHandler(
            $this->turns->timelines($sessions, new PartyMemberService($this->participants), $transaction, $events, $settings->hosting()),
            $identities,
            $settings->hosting(),
        );
    }

    public function testTheHostHandsThePartyToAMemberAndTheRoomHearsIt(): void
    {
        $revision = $this->session?->getRevision();

        ($this->handler)($this->transfer(by: 'host', to: 'guest'));

        self::assertTrue($this->session?->isHostedBy($this->userIds['guest']), 'The session names the new host.');
        self::assertSame(['host' => MemberRole::Member, 'guest' => MemberRole::Host, 'visitor' => MemberRole::Member], $this->roles());
        self::assertSame(['host', 'guest', 'visitor'], $this->liveNames(), 'Everyone stays in the party.');
        self::assertGreaterThan($revision, $this->session->getRevision(), 'The new host is a new revision of the party.');
        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(PartyTimelineChanged::class, $this->dispatched[0]);
    }

    public function testTheHostOfAnEndedPartyHandsNothingOn(): void
    {
        $this->session?->endSession();

        $refused = $this->refusalOf($this->transfer(by: 'host', to: 'guest'));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::Ended, $refused->refusal);
        self::assertTrue($this->session?->isHostedBy($this->userIds['host']));
    }

    public function testTheHostCannotHandThePartyToAMemberWhoMayNotHost(): void
    {
        $refused = $this->refusalOf($this->transfer(by: 'host', to: 'visitor'));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::MayNotHost, $refused->refusal);
        self::assertSame('The new host may not host parties. Choose another member.', $refused->getMessage());
        self::assertTrue($this->session?->isHostedBy($this->userIds['host']), 'The session still names its host.');
        self::assertSame(['host' => MemberRole::Host, 'guest' => MemberRole::Member, 'visitor' => MemberRole::Member], $this->roles());
        self::assertSame([], $this->dispatched);
    }

    public function testTheHostCannotHandThePartyToAnAwayMember(): void
    {
        // The guest's lease lapsed a second ago while the host's still holds, so the turn finds the
        // guest away; a granted role would pass straight back to the host, the earliest-joined
        // present member who may host.
        $guest = $this->participants->stored($this->userIds['guest'], $this->sessionId) ?? self::fail('The guest is not stored.');
        $guest->renewLease($this->turns->now->modify('-61 seconds'));
        $this->participants->put($guest);

        $refused = $this->refusalOf($this->transfer(by: 'host', to: 'guest'));

        self::assertSame(InvalidInputException::class, $refused::class);
        self::assertSame('The new host is away. Hand the party over once they are back.', $refused->getMessage());
        self::assertTrue($this->session?->isHostedBy($this->userIds['host']), 'The session still names its host.');
        self::assertSame(['host' => MemberRole::Host, 'guest' => MemberRole::Member, 'visitor' => MemberRole::Member], $this->roles());
        self::assertSame([], $this->dispatched);
    }

    /** @return iterable<string, array{string, string, class-string<\Throwable>, string}> the caller, the named target, the refusal and its message */
    public static function refusals(): iterable
    {
        yield 'the host names themself' => ['host', 'host', InvalidInputException::class, 'The new host already hosts the party.'];
        yield 'the host names a user who is not a member' => ['host', 'outsider', InvalidInputException::class, 'The new host is not a party member.'];
        yield 'the host names a user who left the party' => ['host', 'former', InvalidInputException::class, 'The new host is not a party member.'];
        yield 'the host names an unknown user' => ['host', 'unknown', NotFoundException::class, 'User not found.'];
        yield 'a member who is not the host names a member' => ['guest', 'host', AccessDeniedException::class, 'Only the host may transfer the party.'];
        // Refused before the target is looked up, so the answer does not say whether the user exists.
        yield 'a member who is not the host names an unknown user' => ['guest', 'unknown', AccessDeniedException::class, 'Only the host may transfer the party.'];
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('refusals')]
    public function testARefusedTransferChangesNeitherTheHostNorTheRoles(string $by, string $to, string $refusal, string $message): void
    {
        $refused = $this->refusalOf($this->transfer($by, $to));

        self::assertSame($refusal, $refused::class);
        self::assertSame($message, $refused->getMessage());
        self::assertTrue($this->session?->isHostedBy($this->userIds['host']), 'The session still names its host.');
        self::assertSame(['host' => MemberRole::Host, 'guest' => MemberRole::Member, 'visitor' => MemberRole::Member], $this->roles());
        self::assertSame([], $this->dispatched);
    }

    public function testATransferOfAPartyThatDoesNotExistAnswersAsAnyMissingResource(): void
    {
        $this->session = null;

        $refused = $this->refusalOf($this->transfer(by: 'host', to: 'guest'));

        // The shared not-found outcome, translated with the key a route's notFound() uses, so a
        // refused caller reads exactly as for a missing party in every request language.
        self::assertInstanceOf(NotFoundException::class, $refused);
        self::assertInstanceOf(TranslatableInterface::class, $refused);
        self::assertSame('errors.not_found.resource', $refused->trans(new IdentityTranslator()));
        self::assertSame(PartyNotFoundException::class, $refused::class);
        self::assertSame('Resource not found.', $refused->getMessage());
    }

    private function transfer(string $by, string $to): TransferHostCommand
    {
        return new TransferHostCommand($this->sessionId, $this->userIds[$by], $this->publicIds[$to]);
    }

    private function refusalOf(TransferHostCommand $command): \Throwable
    {
        try {
            ($this->handler)($command);
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $refused) {
            return $refused;
        }

        self::fail('The transfer was not refused.');
    }

    /** @return array<string, MemberRole> the stored session's role for each live participant, by user name */
    private function roles(): array
    {
        $session = $this->session ?? self::fail('No party is stored.');
        $roles = [];
        foreach ($this->liveNames() as $name) {
            $roles[$name] = $session->roleOf($this->userIds[$name]);
        }

        return $roles;
    }

    /** @return list<string> the names of the users who take part live, in the order of USERS */
    private function liveNames(): array
    {
        return array_values(array_filter(
            self::USERS,
            fn (string $name): bool => $this->participants->stored($this->userIds[$name], $this->sessionId)?->isLive() === true,
        ));
    }
}
