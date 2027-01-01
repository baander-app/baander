<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Party;

use App\Activity\Infrastructure\Doctrine\ActivityAccountDeletionLock;
use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\CommandHandler\User\DeleteUserHandler;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Infrastructure\Doctrine\AdministratorActionStore;
use App\Books\Infrastructure\Doctrine\BooksAccountDeletionLock;
use App\Party\Application\Command\InvitePartyMemberCommand;
use App\Party\Application\Command\PurgeEndedPartiesCommand;
use App\Party\Application\Command\RemovePartyMemberCommand;
use App\Party\Application\CommandHandler\InvitePartyMemberHandler;
use App\Party\Application\CommandHandler\PurgeEndedPartiesHandler;
use App\Party\Application\CommandHandler\RemovePartyMemberHandler;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyMediaDurationPortInterface;
use App\Party\Application\Service\PartyAccountDeparture;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Infrastructure\Doctrine\DatabasePartyClock;
use App\Party\Infrastructure\Doctrine\PartyCommandReceipts;
use App\Party\Infrastructure\Doctrine\PartyUserLocks;
use App\Party\Infrastructure\Doctrine\Repository\PartyBarRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyJoinRequestRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyRoomMemberRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyRoomRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Party\Infrastructure\PartyMemberService;
use App\Party\Infrastructure\PartyPublicIdentity;
use App\Party\Infrastructure\PartySessionService;
use App\Reading\Infrastructure\Doctrine\ReadingAccountDeletionLock;
use App\Recommendation\Infrastructure\Doctrine\RecommendationAccountDeletionLock;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Infrastructure\Doctrine\SpokenAudioAccountDeletionLock;
use App\Tests\Fixtures\Auth\SuperAdminRemovalRace;
use App\Tests\Fixtures\Shared\Deletions;
use App\Tests\Support\LockOrder\RecordingConnection;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Transcode\Infrastructure\Doctrine\TranscodeAccountDeletionLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The production account deletion, party turns and ended-party purge over one disposable schema,
 * shared by PartyDeletionLockOrderTest and the child process it runs (party-deletion.php) as a
 * second PostgreSQL session, by AccountDeletionTranscodeLockTest, AccountDeletionMergeLockTest and
 * PartyPreviewLockTest. The schema copies the users table, every party table and the Transcode
 * tables a user's deletion reaches, with their indexes, and adds back the foreign keys among them
 * in the order the migrated schema created them, so a deletion's and a purge's cascades fire in
 * the migrated order. The play and love tables are copied only by AccountDeletionMergeLockTest;
 * elsewhere the deletion's lock of them reads the public tables, where the test's users hold no row.
 */
final class PartyDeletionRace
{
    /** The tables the deletion's and the purge's cascades reach. */
    public const array TABLES = [
        'users',
        'party_rooms',
        'party_sessions',
        'party_items',
        'party_participants',
        'party_invitations',
        'party_bars',
        'party_join_requests',
        'party_room_members',
        'party_command_receipts',
        'party_events',
        'transcode_jobs',
        'transcode_sessions',
        'transcode_runtime_state',
        'transcode_control_receipts',
        'disc_menu_sessions',
        'user_settings',
        'administrator_actions',
    ];

    /** Every queued item lasts this long, so an item cued a minute ago has played to its end. */
    public const float ITEM_SECONDS = 1.0;

    /**
     * Copies the tables into the schema and adds back the foreign keys among them, oldest first.
     *
     * PostgreSQL fires the actions of foreign keys in the order of their trigger names, which end in an
     * OID and are compared as text. A copy during which the OIDs pass a power of ten, as from 99999 to
     * 100000, therefore fires them in another order. The copy after it lies behind that number.
     */
    public static function createSchema(Connection $connection, string $schema): void
    {
        self::copyTables($connection, $schema);
        $differs = static fn (string $table): bool => self::deleteActions($connection, 'public', $table) !== self::deleteActions($connection, $schema, $table);
        if (array_any(['users', 'party_sessions'], $differs)) {
            $connection->executeStatement('DROP SCHEMA ' . $schema . ' CASCADE');
            self::copyTables($connection, $schema);
        }
    }

    private static function copyTables(Connection $connection, string $schema): void
    {
        // Read under the public search path, so the definitions name the referenced tables unqualified
        // and resolve to the copies once the schema leads the path.
        $connection->executeStatement('SET search_path TO public');
        $keys = $connection->fetchAllAssociative(
            <<<'SQL'
                SELECT constraint_row.conname AS name, owner.relname AS owner, pg_get_constraintdef(constraint_row.oid) AS definition
                FROM pg_constraint constraint_row
                JOIN pg_class owner ON owner.oid = constraint_row.conrelid
                JOIN pg_class referenced ON referenced.oid = constraint_row.confrelid
                WHERE constraint_row.contype = 'f'
                  AND owner.relnamespace = 'public'::regnamespace
                  AND owner.relname = ANY(CAST(:tables AS text[]))
                  AND referenced.relname = ANY(CAST(:tables AS text[]))
                ORDER BY constraint_row.oid
                SQL,
            ['tables' => self::tableArray()],
        );

        $connection->executeStatement('CREATE SCHEMA ' . $schema);
        $connection->executeStatement('SET search_path TO ' . $schema . ', public');
        foreach (self::TABLES as $table) {
            $connection->executeStatement('CREATE TABLE ' . $table . ' (LIKE public.' . $table . ' INCLUDING ALL)');
        }
        foreach ($keys as $key) {
            $connection->executeStatement(sprintf('ALTER TABLE %s ADD CONSTRAINT %s %s', $key['owner'], $key['name'], $key['definition']));
        }
    }

    /**
     * The foreign keys whose actions a DELETE from the table fires, in firing order: by trigger
     * name, which PostgreSQL compares bytewise.
     *
     * @return list<string> the constraint names
     */
    public static function deleteActions(Connection $connection, string $schema, string $table): array
    {
        return array_map(strval(...), $connection->fetchFirstColumn(
            <<<'SQL'
                SELECT constraint_row.conname
                FROM pg_trigger trigger_row
                JOIN pg_constraint constraint_row ON constraint_row.oid = trigger_row.tgconstraint
                JOIN pg_class referenced ON referenced.oid = trigger_row.tgrelid
                JOIN pg_class owner ON owner.oid = constraint_row.conrelid
                WHERE referenced.relnamespace = CAST(:schema AS regnamespace)
                  AND referenced.relname = :table
                  AND trigger_row.tgisinternal
                  AND trigger_row.tgtype & 8 <> 0
                  AND owner.relname = ANY(CAST(:tables AS text[]))
                ORDER BY trigger_row.tgname COLLATE "C"
                SQL,
            ['schema' => $schema, 'table' => $table, 'tables' => self::tableArray()],
        ));
    }

    public static function entityManager(Connection $connection): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfig([
            dirname(__DIR__, 3) . '/src/Auth/Infrastructure/Doctrine/Entity',
            dirname(__DIR__, 3) . '/src/Party/Infrastructure/Doctrine/Entity',
        ], isDevMode: true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);

        return new EntityManager($connection, $config);
    }

    /** Deletes the account through the production handler, with the party's account departure. */
    public static function delete(EntityManager $manager, string $email): void
    {
        $users = SuperAdminRemovalRace::users($manager);
        $transaction = PartyCreationRace::transaction($manager, null);
        $departure = new PartyAccountDeparture(
            new SyncedPartySessionRepository($manager),
            new PartyItemRepository($manager),
            self::timelines($manager, $transaction),
            new PartyRoomRepository($manager),
            [new TranscodeAccountDeletionLock($manager->getConnection()), new ActivityAccountDeletionLock($manager->getConnection()), new RecommendationAccountDeletionLock($manager->getConnection()), new ReadingAccountDeletionLock($manager->getConnection()), new SpokenAudioAccountDeletionLock($manager->getConnection()), new BooksAccountDeletionLock($manager->getConnection())],
        );

        $handler = new DeleteUserHandler(
            new UserLookup($users),
            $users,
            Deletions::in($transaction, $manager->getConnection()),
            new SuperAdminContinuity($users),
            self::noLiveConnections(),
            new NullLogger(),
            [$departure],
        );
        RecordingConnection::withoutRecording(static fn () => $handler(new DeleteUserCommand($email)));
    }

    public static function invite(EntityManager $manager, Uuid $host, Uuid $party, PublicId $user): void
    {
        $events = new EventDispatcher();
        $handler = new InvitePartyMemberHandler(self::timelines($manager, PartyCreationRace::transaction($manager, null)), self::guestList($manager), $events);

        $handler(new InvitePartyMemberCommand($party, $host, $user));
    }

    /** An administrator at the console takes the user out of the party. */
    public static function removeByAdministrator(EntityManager $manager, Uuid $party, PublicId $user): void
    {
        $handler = new RemovePartyMemberHandler(self::timelines($manager, PartyCreationRace::transaction($manager, null)), self::guestList($manager), new AdministratorActionStore($manager->getConnection()), new NullLogger());

        $handler(new RemovePartyMemberCommand($party, null, $user, byAdministrator: true));
    }

    public static function recordEndedParty(Connection $connection, string $administrator): void
    {
        $connection->transactional(static fn () => new AdministratorActionStore($connection)->record(AdministratorAction::PartyEnded, $administrator));
    }

    /** @return string the purge's outcome, as the scheduler records it */
    public static function purge(EntityManager $manager): string
    {
        $handler = new PurgeEndedPartiesHandler(new SyncedPartySessionRepository($manager), new class implements JobCancellationCheckpointInterface {
            public function check(): void
            {
            }
        });

        return $handler(new PurgeEndedPartiesCommand());
    }

    /**
     * Runs the command and answers how it ended: `done` with what it returned, or the refusal's
     * code, the not-found message, the denial's message, or the database error that failed it.
     *
     * @param \Closure(): mixed $command
     *
     * @return array<string, string|true>
     */
    public static function outcome(\Closure $command): array
    {
        try {
            $result = $command();
        } catch (PartyRefusedException $refused) {
            return ['refused' => (string) $refused->details['reason']];
        } catch (NotFoundException $missing) {
            return ['not_found' => $missing->getMessage()];
        } catch (AccessDeniedException $denied) {
            return ['denied' => $denied->getMessage()];
        } catch (DriverException $failure) {
            return ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
        }

        return ['done' => is_string($result) ? $result : true];
    }

    /**
     * Starts the child session, which runs the command and prints its outcome.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function start(string $schema, string $command, string ...$arguments): array
    {
        return PartyRaceChild::start('party-deletion.php', 'party_deletion_', $schema, $command, ...$arguments);
    }

    public static function timelines(EntityManager $manager, TransactionPortInterface $transaction): PartyTimelines
    {
        return new PartyTimelines(
            new PartySessionService(new SyncedPartySessionRepository($manager)),
            new PartyMemberService(new PartyParticipantRepository($manager)),
            new PartyItemRepository($manager),
            new DatabasePartyClock($manager->getConnection()),
            self::itemLengths(),
            new PartySettings()->hosting(),
            new PartyCommandReceipts($manager),
            $transaction,
            new EventDispatcher(),
        );
    }

    public static function guestList(EntityManager $manager): PartyGuestList
    {
        $connection = $manager->getConnection();

        return new PartyGuestList(
            new PartyInvitationService(new PartyInvitationRepository($manager)),
            new PartyBarRepository($manager),
            new PartyJoinRequestRepository($manager),
            new PartyUserLocks($connection),
            new PartyPublicIdentity($connection, self::itemLengths()),
            new EventDispatcher(),
            new PartyRoomMemberRepository($manager),
        );
    }

    public static function itemLengths(): PartyMediaDurationPortInterface
    {
        return new class implements PartyMediaDurationPortInterface {
            public function duration(MediaKind $kind, Uuid $mediaId): float
            {
                return PartyDeletionRace::ITEM_SECONDS;
            }
        };
    }

    /** No web server runs in these processes, so there are no connections to close. */
    private static function noLiveConnections(): LiveConnectionsPortInterface
    {
        return new class implements LiveConnectionsPortInterface {
            public function closeForUser(Uuid $userId): int
            {
                return 0;
            }

            public function closeForAccessTokens(array $accessTokenIds): int
            {
                return 0;
            }
        };
    }

    private static function tableArray(): string
    {
        return '{' . implode(',', self::TABLES) . '}';
    }
}
