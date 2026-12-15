<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Domain\Model\PartyBar;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyJoinRequest;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\Repository\PartyBarRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyJoinRequestRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyRoomRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyDeletionRace;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An account deletion locks every party a row names the user in before it writes, so none of the
 * user row's foreign key actions waits on a party row a turn holds. The catalogue decides which
 * rows name a user: every foreign key from a party table to users(id) is a path lockPartiesOf takes,
 * except party_room_members, whose rows name a room and no party. A party linked to the user by
 * one path alone is locked, and a party that does not name the user is not.
 *
 * The repository runs over a disposable schema whose tables copy the migrated ones with their
 * indexes and foreign keys; a second session asks for each party's row with NOWAIT.
 */
final class PartyDeletionLockCoverageTest extends TestCase
{
    /** The foreign keys to users whose rows name a room, not a party. */
    private const array ROOM_PATHS = ['party_room_members.user_id'];

    private Connection $observer;
    private Connection $writer;
    private Connection $gate;
    private EntityManager $manager;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'party_lock_coverage_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        PartyDeletionRace::createSchema($this->observer, $this->schema);
        $this->writer = PartyCreationRace::connect($this->schema);
        $this->manager = PartyDeletionRace::entityManager($this->writer);
        $this->gate = PartyCreationRace::connect($this->schema);
    }

    protected function tearDown(): void
    {
        foreach ([$this->gate ?? null, $this->writer ?? null] as $connection) {
            while ($connection?->isTransactionActive() === true) {
                $connection->rollBack();
            }
            $connection?->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /**
     * Every path from a party row to a user, by the foreign key column that names the user.
     *
     * @return array<string, array{string}>
     */
    public static function paths(): array
    {
        $paths = [
            'party_sessions.host_user_id',
            'party_rooms.owner_user_id',
            'party_items.added_by',
            'party_participants.user_id',
            'party_invitations.user_id',
            'party_bars.user_id',
            'party_join_requests.user_id',
            'party_events.user_id',
        ];

        return array_combine($paths, array_map(static fn (string $path): array => [$path], $paths));
    }

    public function testEveryForeignKeyFromAPartyTableToAUserIsAPathTheDeletionLocks(): void
    {
        $keys = $this->observer->fetchFirstColumn(
            <<<'SQL'
                SELECT owner.relname || '.' || string_agg(attribute.attname, ',' ORDER BY key.position)
                FROM pg_constraint constraint_row
                JOIN pg_class owner ON owner.oid = constraint_row.conrelid
                CROSS JOIN LATERAL unnest(constraint_row.conkey) WITH ORDINALITY AS key (attnum, position)
                JOIN pg_attribute attribute ON attribute.attrelid = constraint_row.conrelid AND attribute.attnum = key.attnum
                WHERE constraint_row.contype = 'f'
                  AND constraint_row.confrelid = 'public.users'::regclass
                  AND constraint_row.confkey = ARRAY[(SELECT attnum FROM pg_attribute WHERE attrelid = 'public.users'::regclass AND attname = 'id')]
                  AND owner.relnamespace = 'public'::regnamespace
                  AND owner.relname LIKE 'party\_%'
                GROUP BY constraint_row.oid, owner.relname
                ORDER BY 1
                SQL,
        );
        $covered = [...array_keys(self::paths()), ...self::ROOM_PATHS];
        sort($covered);

        self::assertSame($covered, $keys, 'A foreign key from a party table to users needs a branch in lockPartiesOf and a path here.');

        $tables = $this->observer->fetchFirstColumn(
            "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p') AND relname LIKE 'party\\_%' ORDER BY relname",
        );
        $copied = array_values(array_filter(PartyDeletionRace::TABLES, static fn (string $table): bool => str_starts_with($table, 'party_')));
        sort($copied);
        self::assertSame($tables, $copied, 'The race schema copies every party table, so its cascades are the migrated ones.');
    }

    #[DataProvider('paths')]
    public function testTheDeletionsLockTakesAPartyThatNamesTheUserOnlyThrough(string $path): void
    {
        $user = $this->user();
        $host = $this->user();
        $named = $this->partyNaming($path, $user, $host);
        $other = $this->party(SyncedPartySession::create($host, PartyKind::WatchParty));

        $this->writer->beginTransaction();
        new SyncedPartySessionRepository($this->manager)->lockPartiesOf($user);

        self::assertSame(
            ['named' => true, 'other' => false],
            ['named' => $this->isLocked($named), 'other' => $this->isLocked($other)],
            'The lock takes the party linked through ' . $path . ' and no other.',
        );
    }

    /** A party that names the user only through the path; the host takes part in it. */
    private function partyNaming(string $path, Uuid $user, Uuid $host): Uuid
    {
        if ($path === 'party_sessions.host_user_id') {
            return $this->party(SyncedPartySession::create($user, PartyKind::WatchParty));
        }
        if ($path === 'party_rooms.owner_user_id') {
            $room = PartyRoom::open($user, 'Movie night');
            new PartyRoomRepository($this->manager)->save($room);

            return $this->party(SyncedPartySession::create($host, PartyKind::WatchParty, roomId: $room->getId()), $host);
        }

        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        $party = $this->party($session, $host);
        switch ($path) {
            case 'party_items.added_by':
                new PartyItemRepository($this->manager)->save(PartyItem::queue($session, MediaKind::Video, Uuid::v4(), $user, 0));
                break;
            case 'party_participants.user_id':
                $this->leftMember($party, $user);
                break;
            case 'party_invitations.user_id':
                new PartyInvitationService(new PartyInvitationRepository($this->manager))->invite($user, $party);
                break;
            case 'party_bars.user_id':
                new PartyBarRepository($this->manager)->save(PartyBar::impose($user, $party, BarSource::RemovedByHost));
                break;
            case 'party_join_requests.user_id':
                new PartyJoinRequestRepository($this->manager)->save(PartyJoinRequest::ask($user, $party, new DateTimeImmutable()));
                break;
            case 'party_events.user_id':
                $this->writer->executeStatement(
                    "INSERT INTO party_events (id, session_id, user_id, action, occurred_at) VALUES (?, ?, ?, 'play', now())",
                    [Uuid::v4()->toString(), $party->toString(), $user->toString()],
                );
                break;
            default:
                throw new \LogicException('No party names a user through ' . $path . '.');
        }
        $this->manager->clear();

        return $party;
    }

    private function user(): Uuid
    {
        $id = Uuid::v4();
        $this->writer->executeStatement(
            'INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
            [$id->toString(), new PublicId()->toString(), 'Party guest', bin2hex(random_bytes(8)) . '@baander.app', 'test-only'],
        );

        return $id;
    }

    private function party(SyncedPartySession $session, Uuid ...$members): Uuid
    {
        new SyncedPartySessionRepository($this->manager)->save($session);
        foreach ($members as $member) {
            new PartyParticipantRepository($this->manager)->save(PartyParticipant::join($member, $session->getId()));
        }
        $this->manager->clear();

        return $session->getId();
    }

    private function leftMember(Uuid $party, Uuid $user): void
    {
        $participant = PartyParticipant::join($user, $party, new DateTimeImmutable('-10 minutes'));
        $participant->leave(LeaveReason::Left, new DateTimeImmutable('-5 minutes'));
        new PartyParticipantRepository($this->manager)->save($participant);
    }

    /** Whether another transaction holds the party's row, asked without waiting for it. */
    private function isLocked(Uuid $party): bool
    {
        try {
            $this->gate->fetchOne('SELECT id FROM party_sessions WHERE id = ? FOR UPDATE NOWAIT', [$party->toString()]);
        } catch (DriverException $refused) {
            if ($refused->getSQLState() === '55P03') {
                return true;
            }
            throw $refused;
        }

        return false;
    }
}
