<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Party;

use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\CommandHandler\CreatePartySessionHandler;
use App\Party\Application\Port\PartyMediaDurationPortInterface;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Infrastructure\Doctrine\DatabasePartyClock;
use App\Party\Infrastructure\Doctrine\PartyCommandReceipts;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Party\Infrastructure\PartyMemberService;
use App\Party\Infrastructure\PartySessionService;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\Tests\Unit\Party\Application\PartySettings;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The production party creation over one disposable schema, shared by PartyCreationLimitRaceTest
 * and the child process it runs (party-creation.php) as a second PostgreSQL session. The
 * server's party settings are the production definitions over in-memory stores.
 */
final class PartyCreationRace
{
    /** The tables a creation writes; copies of the migrated ones carry their indexes but no foreign keys. */
    public const array TABLES = ['party_sessions', 'party_items', 'party_participants', 'party_invitations'];

    /** A connection whose session uses the fixture schema; extension types stay in public. */
    public static function connect(string $schema, ?string $applicationName = null): Connection
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            throw new \LogicException('OUTBOX_TEST_DATABASE_URL must name a disposable PostgreSQL database.');
        }
        CustomTypesRegistrar::register();
        $dbal = new Configuration();
        $dbal->setMiddlewares([new BaanderDriverMiddleware()]);
        $connection = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url), $dbal);
        $connection->executeStatement('SET search_path TO ' . $schema . ', public');
        if ($applicationName !== null) {
            $connection->executeQuery("SELECT set_config('application_name', :name, false)", ['name' => $applicationName])->free();
        }

        return $connection;
    }

    public static function entityManager(Connection $connection): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/src/Party/Infrastructure/Doctrine/Entity'], isDevMode: true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);

        return new EntityManager($connection, $config);
    }

    /**
     * Creates a party for the host through the production handler, with the server allowing
     * this many parties at once.
     *
     * @param (callable(): void)|null $beforeCommit Runs inside the creation's transaction, after its writes
     */
    public static function create(EntityManager $manager, Uuid $host, int $concurrentLimit, ?callable $beforeCommit = null): SyncedPartySession
    {
        $settings = new PartySettings();
        $settings->setSystem(PartySettingDefinitions::MAX_CONCURRENT, $concurrentLimit);
        $sessions = new PartySessionService(new SyncedPartySessionRepository($manager));
        $members = new PartyMemberService(new PartyParticipantRepository($manager));
        $items = new PartyItemRepository($manager);
        $events = new EventDispatcher();
        $transaction = self::transaction($manager, $beforeCommit);
        $handler = new CreatePartySessionHandler(
            $sessions,
            $members,
            $items,
            $events,
            new PartyInvitationService(new PartyInvitationRepository($manager)),
            $transaction,
            $settings->limits(),
            $settings->hosting(),
            new PartyTimelines(
                $sessions,
                $members,
                $items,
                new DatabasePartyClock($manager->getConnection()),
                self::unknownLengths(),
                $settings->hosting(),
                new PartyCommandReceipts($manager),
                $transaction,
                $events,
            ),
        );

        return $handler(new CreatePartySessionCommand($host, Uuid::v4()));
    }

    /**
     * Starts the child session, which creates a party for the host and prints the party's public
     * ID, or the reason the creation was refused.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function start(string $schema, Uuid $host, int $concurrentLimit): array
    {
        $application = 'party_creation_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the creation output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/party-creation.php', $schema, $application, $host->toString(), (string) $concurrentLimit],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the creation.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /** The schema holds no catalogue, so no queued item has a known length. */
    private static function unknownLengths(): PartyMediaDurationPortInterface
    {
        return new class implements PartyMediaDurationPortInterface {
            public function duration(MediaKind $kind, Uuid $mediaId): ?float
            {
                return null;
            }
        };
    }

    /**
     * DoctrineTransaction's boundary without its Swoole service pool handling.
     *
     * @param (callable(): void)|null $beforeCommit Runs inside the transaction, after all of its writes
     */
    private static function transaction(EntityManager $manager, ?callable $beforeCommit): TransactionPortInterface
    {
        return new readonly class ($manager, $beforeCommit) implements TransactionPortInterface {
            /** @param (callable(): void)|null $beforeCommit */
            public function __construct(private EntityManager $manager, private mixed $beforeCommit)
            {
            }

            public function run(callable $operation): mixed
            {
                return $this->manager->getConnection()->transactional(function () use ($operation): mixed {
                    $result = $operation();
                    $this->manager->flush();
                    if ($this->beforeCommit !== null) {
                        ($this->beforeCommit)();
                    }

                    return $result;
                });
            }
        };
    }
}
