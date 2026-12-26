<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Party\Application\Command\DeclinePartyInvitationCommand;
use App\Party\Application\Command\InvitePartyMemberCommand;
use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Command\LeavePartySessionCommand;
use App\Party\Application\Command\RevokePartyInvitationCommand;
use App\Party\Application\Command\TransferHostCommand;
use App\Party\Application\CommandHandler\DeclinePartyInvitationHandler;
use App\Party\Application\CommandHandler\InvitePartyMemberHandler;
use App\Party\Application\CommandHandler\JoinPartySessionHandler;
use App\Party\Application\CommandHandler\LeavePartySessionHandler;
use App\Party\Application\CommandHandler\RevokePartyInvitationHandler;
use App\Party\Application\CommandHandler\TransferHostHandler;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMediaDurationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\InvitationStanding;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\DatabasePartyClock;
use App\Party\Infrastructure\Doctrine\PartyCommandReceipts;
use App\Party\Infrastructure\Doctrine\PartyUserLocks;
use App\Party\Infrastructure\Doctrine\Repository\PartyBarRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyJoinRequestRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyRoomMemberRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Party\Infrastructure\PartyMemberService;
use App\Party\Infrastructure\PartyPublicIdentity;
use App\Party\Infrastructure\PartySessionService;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\DoctrineTransaction;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\Tests\Support\LockOrder\RecordedConnection;
use App\Tests\Unit\Party\Application\PartySettings;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\TransactionRequiredException;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Changes to a party's membership take turns on the party's row, and each decides on the row as
 * it is stored once its turn comes, not as the request loaded it earlier.
 *
 * The production handlers, services and repositories run over two PostgreSQL sessions, each with
 * its own entity manager, in a disposable schema. The tables copy the migrated ones with their
 * indexes; the participant table gets its foreign key to the party again, which a copy leaves out.
 */
final class PartyMembershipSerializationTest extends TestCase
{
    private Connection $first;
    private Connection $second;
    private EntityManager $manager;
    private EntityManager $competitor;
    private string $schema;

    /** @var list<object> the events the handlers dispatched */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        CustomTypesRegistrar::register();
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);
        $dbal = new Configuration();
        $dbal->setMiddlewares([new BaanderDriverMiddleware()]);
        $this->first = RecordedConnection::open($params, $dbal);
        $this->second = RecordedConnection::open($params, $dbal);
        $this->schema = 'party_membership_' . bin2hex(random_bytes(8));
        $this->first->executeStatement('CREATE SCHEMA ' . $this->schema);
        foreach ([$this->first, $this->second] as $connection) {
            $connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        }
        foreach (['users', 'party_sessions', 'party_items', 'party_participants', 'party_invitations', 'party_bars', 'party_join_requests'] as $table) {
            $this->first->executeStatement('CREATE TABLE ' . $table . ' (LIKE public.' . $table . ' INCLUDING ALL)');
        }
        $this->first->executeStatement('ALTER TABLE party_participants ADD FOREIGN KEY (session_id) REFERENCES party_sessions (id) ON DELETE CASCADE');

        $this->manager = $this->entityManager($this->first);
        $this->competitor = $this->entityManager($this->second);
    }

    protected function tearDown(): void
    {
        $connections = array_filter([$this->second ?? null, $this->first ?? null]);
        foreach ($connections as $connection) {
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
        if (isset($this->first, $this->schema)) {
            $this->first->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
        }
        foreach ($connections as $connection) {
            $connection->close();
        }
    }

    public function testALeaveAndAHostTransferFailOnTheHeldPartyLockAndChangeNothing(): void
    {
        [$party, [$host, $guest]] = $this->party(guests: 1);
        $before = $this->stored($party);

        // Another change of the same party is under way in the second session.
        $this->second->beginTransaction();
        self::assertNotNull($this->sessions($this->competitor)->lockByUuid($party));
        $this->first->executeStatement("SET lock_timeout = '200ms'");

        $changes = [
            'leave' => fn () => $this->leave($this->manager, $party, $guest),
            'host transfer' => fn () => $this->transferHost($this->manager, $party, $host, $guest),
        ];
        foreach ($changes as $name => $change) {
            try {
                $change();
                self::fail('The ' . $name . ' did not wait for the party\'s row lock.');
            } catch (DriverException $refused) {
                self::assertSame('55P03', $refused->getSQLState(), 'The ' . $name . ' ends on the lock timeout.');
            }
        }
        $this->second->rollBack();

        self::assertSame($before, $this->stored($party));
        self::assertSame([], $this->dispatched);
    }

    public function testAnInviteADeclineAndARevokeFailOnTheHeldPartyLockAndChangeNothing(): void
    {
        [$party, [$host, $guest, $uninvited]] = $this->party(guests: 2);
        // The guest holds an invitation for the revoke to delete and a participation for it to
        // end; the third user holds no invitation for the invite to write.
        $this->invitations($this->manager)->invite($guest->getId(), $party);
        $this->manager->clear();
        $before = [$this->stored($party), $this->invited($party)];
        self::assertSame([$guest->getId()->toString()], $before[1]);

        // Another change of the same party is under way in the second session.
        $this->second->beginTransaction();
        self::assertNotNull($this->sessions($this->competitor)->lockByUuid($party));
        $this->first->executeStatement("SET lock_timeout = '200ms'");

        $changes = [
            'invite' => fn () => $this->invite($this->manager, $party, $host, $uninvited),
            'decline' => fn () => $this->decline($this->manager, $party, $guest),
            'revoke' => fn () => $this->revoke($this->manager, $party, $host, $guest),
        ];
        foreach ($changes as $name => $change) {
            try {
                $change();
                self::fail('The ' . $name . ' did not wait for the party\'s row lock.');
            } catch (DriverException $refused) {
                self::assertSame('55P03', $refused->getSQLState(), 'The ' . $name . ' ends on the lock timeout.');
            }
        }
        $this->second->rollBack();

        self::assertSame($before, [$this->stored($party), $this->invited($party)]);
        self::assertSame([], $this->dispatched);
    }

    public function testAJoinFailsOnTheHeldPartyLockAndAddsNoMember(): void
    {
        [$party, [, $member]] = $this->party(guests: 1);
        // One joiner is a member already, which writes nothing that refers to the party; the
        // other holds an invitation and has not joined yet.
        $invited = $this->user();
        $this->manager->flush();
        $this->invitations($this->manager)->invite($invited->getId(), $party);
        $this->manager->clear();
        $before = [$this->stored($party), $this->invited($party)];
        self::assertSame([$invited->getId()->toString()], $before[1]);

        // Another change of the same party is under way in the second session.
        $this->second->beginTransaction();
        self::assertNotNull($this->sessions($this->competitor)->lockByUuid($party));
        $this->first->executeStatement("SET lock_timeout = '200ms'");

        foreach (['returning member' => $member, 'invited user' => $invited] as $name => $joiner) {
            try {
                $this->join($this->manager, $party, $joiner);
                self::fail('The join of the ' . $name . ' did not wait for the party\'s row lock.');
            } catch (DriverException $refused) {
                self::assertSame('55P03', $refused->getSQLState(), 'The join of the ' . $name . ' ends on the lock timeout.');
            }
        }
        $this->second->rollBack();

        self::assertSame($before, [$this->stored($party), $this->invited($party)]);
        self::assertSame([], $this->dispatched);
    }

    public function testALeaveDecidesOnTheHostACompetingTransferCommittedAfterTheSessionWasLoaded(): void
    {
        [$party, [$host, $guest, $latest]] = $this->party(guests: 2);

        // A route loads the session before it dispatches; the entity stays in this manager.
        $loaded = $this->sessions($this->manager)->findByUuid($party);
        self::assertTrue($loaded?->isHostedBy($host->getId()));

        $this->transferHost($this->competitor, $party, $host, $guest);
        self::assertSame($guest->getId()->toString(), $this->stored($party)['host']);
        $this->dispatched = [];
        self::assertTrue(
            $this->sessions($this->manager)->findByUuid($party)?->isHostedBy($host->getId()),
            'The first manager still holds the session as it was before the transfer.',
        );

        $this->leave($this->manager, $party, $guest);

        self::assertSame(
            [
                'host' => $host->getId()->toString(),
                'active' => true,
                'members' => [$host->getId()->toString(), $latest->getId()->toString()],
            ],
            $this->stored($party),
            'The new host left, so the earliest-joined remaining member hosts the party.',
        );
        self::assertSame([MemberLeft::class, PartyTimelineChanged::class], array_map(get_class(...), $this->dispatched));
        self::assertInstanceOf(MemberLeft::class, $this->dispatched[0]);
        self::assertTrue($this->dispatched[0]->getUserId()->equals($guest->getId()));
    }

    public function testAnOnwardTransferByACallerWhoBecameHostAfterTheSessionWasLoadedDecidesOnTheStoredHost(): void
    {
        [$party, [$host, $caller, $third]] = $this->party(guests: 2);

        // A route loads the session and the caller's participation before it dispatches.
        self::assertTrue($this->sessions($this->manager)->findByUuid($party)?->isHostedBy($host->getId()));
        self::assertTrue($this->members($this->manager)->isMember($caller->getId(), $party));

        $this->transferHost($this->competitor, $party, $host, $caller);
        self::assertSame($caller->getId()->toString(), $this->stored($party)['host']);

        $this->transferHost($this->manager, $party, $caller, $third);

        self::assertSame(
            [
                'host' => $third->getId()->toString(),
                'active' => true,
                'members' => [$host->getId()->toString(), $caller->getId()->toString(), $third->getId()->toString()],
            ],
            $this->stored($party),
            'The caller hosted the party once the transfer\'s turn came, so the party passes to the third member.',
        );
    }

    public function testADeclineThatWaitedForTheUsersOwnJoinLeavesTheMemberTheirInvitation(): void
    {
        [$party] = $this->party(guests: 0);
        $invited = $this->user();
        $this->manager->flush();
        $this->invitations($this->manager)->invite($invited->getId(), $party);
        $this->manager->clear();

        // A route loads the session, and the invitation as it stood, before it dispatches.
        self::assertNotNull($this->sessions($this->manager)->findByUuid($party));
        self::assertSame(InvitationStanding::Open, $this->invitations($this->manager)->standing($invited->getId(), $party));

        $this->join($this->competitor, $party, $invited);
        $this->decline($this->manager, $party, $invited);

        self::assertContains($invited->getId()->toString(), $this->stored($party)['members']);
        self::assertNull($this->first->fetchOne('SELECT declined_at FROM party_invitations WHERE user_id = ?', [$invited->getId()->toString()]));
    }

    public function testAJoinThatWaitedForTheUsersOwnDeclineTakesItBack(): void
    {
        [$party] = $this->party(guests: 0);
        $invited = $this->user();
        $this->manager->flush();
        $this->invitations($this->manager)->invite($invited->getId(), $party);
        $this->manager->clear();
        self::assertSame(InvitationStanding::Open, $this->invitations($this->manager)->standing($invited->getId(), $party));

        $this->decline($this->competitor, $party, $invited);
        self::assertIsString($this->first->fetchOne('SELECT declined_at FROM party_invitations WHERE user_id = ?', [$invited->getId()->toString()]));
        $this->join($this->manager, $party, $invited);

        self::assertContains($invited->getId()->toString(), $this->stored($party)['members']);
        self::assertNull($this->first->fetchOne('SELECT declined_at FROM party_invitations WHERE user_id = ?', [$invited->getId()->toString()]));
    }

    public function testAJoinDecidesOnAParticipationACompetingRevokeEndedAfterItWasLoaded(): void
    {
        [$party, [$host, $guest]] = $this->party(guests: 1);
        $this->invitations($this->manager)->invite($guest->getId(), $party);
        $this->manager->clear();

        // A route's membership check loads the guest's participation, live, before it dispatches.
        self::assertTrue($this->members($this->manager)->isMember($guest->getId(), $party));

        $this->revoke($this->competitor, $party, $host, $guest);
        self::assertSame([$host->getId()->toString()], $this->stored($party)['members']);

        try {
            $this->join($this->manager, $party, $guest);
            self::fail('The join let back in a member the host had removed.');
        } catch (PartyRefusedException $refused) {
            // The removal left a bar, and no invitation or live participation.
            self::assertSame(PartyRefusal::RemovedByHost, $refused->refusal);
        }

        self::assertSame(
            ['host' => $host->getId()->toString(), 'active' => true, 'members' => [$host->getId()->toString()]],
            $this->stored($party),
        );
        self::assertSame([], $this->invited($party));
        self::assertSame([MemberLeft::class, PartyTimelineChanged::class], array_map(get_class(...), $this->dispatched), 'Only the revoke told the room anything.');
        self::assertInstanceOf(MemberLeft::class, $this->dispatched[0]);
        self::assertTrue($this->dispatched[0]->getUserId()->equals($guest->getId()));
    }

    public function testThePartyLockIsRefusedOutsideATransaction(): void
    {
        [$party] = $this->party(guests: 0);

        // Without a transaction the lock would end with its statement and order nothing.
        $this->expectException(TransactionRequiredException::class);

        $this->sessions($this->manager)->lockByUuid($party);
    }

    private function join(EntityManager $manager, Uuid $party, UserEntity $user): void
    {
        $handler = new JoinPartySessionHandler(
            $this->timelines($manager),
            $this->members($manager),
            $this->events(),
            (new PartySettings())->limits(),
            $this->sessions($manager),
            new PartyUserLocks($manager->getConnection()),
            $this->guestList($manager),
        );

        $handler(new JoinPartySessionCommand($user->getId(), $party));
    }

    private function leave(EntityManager $manager, Uuid $party, UserEntity $user): void
    {
        $handler = new LeavePartySessionHandler($this->timelines($manager));

        $handler(new LeavePartySessionCommand($user->getId(), $party));
    }

    private function transferHost(EntityManager $manager, Uuid $party, UserEntity $host, UserEntity $target): void
    {
        $handler = new TransferHostHandler(
            $this->timelines($manager),
            $this->identities($manager),
            (new PartySettings())->hosting(),
        );

        $handler(new TransferHostCommand($party, $host->getId(), $target->getPublicId()));
    }

    private function invite(EntityManager $manager, Uuid $party, UserEntity $host, UserEntity $user): void
    {
        $handler = new InvitePartyMemberHandler($this->timelines($manager), $this->guestList($manager), $this->events());

        $handler(new InvitePartyMemberCommand($party, $host->getId(), $user->getPublicId()));
    }

    private function decline(EntityManager $manager, Uuid $party, UserEntity $user): void
    {
        $handler = new DeclinePartyInvitationHandler($this->timelines($manager), $this->guestList($manager));

        $handler(new DeclinePartyInvitationCommand($party, $user->getId()));
    }

    private function revoke(EntityManager $manager, Uuid $party, UserEntity $host, UserEntity $user): void
    {
        $handler = new RevokePartyInvitationHandler($this->timelines($manager), $this->guestList($manager));

        $handler(new RevokePartyInvitationCommand($party, $host->getId(), $user->getPublicId()));
    }

    /** The party timelines on the manager's session, over the database clock; no item in this schema has a known length. */
    private function timelines(EntityManager $manager): PartyTimelines
    {
        return new PartyTimelines(
            $this->sessions($manager),
            $this->members($manager),
            new PartyItemRepository($manager),
            new DatabasePartyClock($manager->getConnection()),
            $this->createStub(PartyMediaDurationPortInterface::class),
            (new PartySettings())->hosting(),
            new PartyCommandReceipts($manager),
            $this->transaction($manager),
            $this->events(),
        );
    }

    private function guestList(EntityManager $manager): PartyGuestList
    {
        return new PartyGuestList(
            $this->invitations($manager),
            new PartyBarRepository($manager),
            new PartyJoinRequestRepository($manager),
            new PartyUserLocks($manager->getConnection()),
            $this->identities($manager),
            $this->events(),
            new PartyRoomMemberRepository($manager),
        );
    }

    private function sessions(EntityManager $manager): PartySessionPortInterface
    {
        return new PartySessionService(new SyncedPartySessionRepository($manager));
    }

    private function members(EntityManager $manager): PartyMemberPortInterface
    {
        return new PartyMemberService(new PartyParticipantRepository($manager));
    }

    private function invitations(EntityManager $manager): PartyInvitationPortInterface
    {
        return new PartyInvitationService(new PartyInvitationRepository($manager));
    }

    private function identities(EntityManager $manager): PartyPublicIdentityPortInterface
    {
        return new PartyPublicIdentity($manager->getConnection(), $this->createStub(PartyMediaDurationPortInterface::class));
    }

    private function transaction(EntityManager $manager): TransactionPortInterface
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $registry->method('resetManager')->willReturn($manager);

        return new DoctrineTransaction($registry, new Swoole());
    }

    private function events(): EventDispatcherInterface
    {
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->dispatched[] = $event;

            return $event;
        });

        return $events;
    }

    /**
     * A committed party in which its host and guests take part, joined a minute apart in that
     * order. Neither manager holds any of it afterwards.
     *
     * @return array{Uuid, list<UserEntity>} the party's ID and its members in joining order, the host first
     */
    private function party(int $guests): array
    {
        $users = [];
        for ($index = 0; $index <= $guests; ++$index) {
            $users[] = $this->user();
        }
        $this->manager->flush();

        $session = SyncedPartySession::create($users[0]->getId(), PartyKind::WatchParty);
        (new SyncedPartySessionRepository($this->manager))->save($session);
        foreach ($users as $index => $user) {
            $participant = PartyParticipant::join($user->getId(), $session->getId());
            (new PartyParticipantRepository($this->manager))->save($participant);
            $this->first->executeStatement(
                "UPDATE party_participants SET joined_at = TIMESTAMPTZ '2026-01-01 10:00:00+00' + make_interval(mins => :minutes) WHERE id = :id",
                ['minutes' => $index, 'id' => $participant->getId()->toString()],
            );
        }
        $this->manager->clear();

        return [$session->getId(), $users];
    }

    /** A user the first manager stores with its next flush. */
    private function user(): UserEntity
    {
        $user = new UserEntity(new PublicId(), 'Party member', bin2hex(random_bytes(8)) . '@baander.app', 'test-only');
        $this->manager->persist($user);

        return $user;
    }

    /**
     * The party as the second session reads it: what is committed.
     *
     * @return array{host: string, active: bool, members: list<string>} the live participants' user IDs, in joining order
     */
    private function stored(Uuid $party): array
    {
        $session = $this->second->fetchAssociative(
            'SELECT host_user_id, ended_at IS NULL AS active FROM party_sessions WHERE id = :id',
            ['id' => $party->toString()],
        );
        self::assertIsArray($session);

        return [
            'host' => (string) $session['host_user_id'],
            'active' => (bool) $session['active'],
            'members' => $this->second->fetchFirstColumn(
                'SELECT user_id FROM party_participants WHERE session_id = :id AND left_at IS NULL ORDER BY joined_at',
                ['id' => $party->toString()],
            ),
        ];
    }

    /**
     * The party's invitations as the second session reads them: what is committed.
     *
     * @return list<string> the invited users' IDs, oldest invitation first
     */
    private function invited(Uuid $party): array
    {
        return $this->second->fetchFirstColumn(
            'SELECT user_id FROM party_invitations WHERE session_id = :id ORDER BY created_at, id',
            ['id' => $party->toString()],
        );
    }

    private function entityManager(Connection $connection): EntityManager
    {
        $orm = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 2) . '/src'], isDevMode: true);
        $orm->setNamingStrategy(new UnderscoreNamingStrategy());
        $orm->enableNativeLazyObjects(true);

        return new EntityManager($connection, $orm);
    }
}
