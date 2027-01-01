<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Download;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\CommandHandler\User\DeleteUserHandler;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Application\Service\UserLookup;
use App\Download\Infrastructure\Departure\DownloadAccountDeparture;
use App\Download\Infrastructure\Doctrine\DownloadEstimateRepository;
use App\Download\Infrastructure\Doctrine\OfflineDownloadRepository;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\SuperAdminRemovalRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Shared\Deletions;
use App\Tests\Support\LockOrder\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Psr\Log\NullLogger;

/**
 * The production account deletion with the download departure, over one disposable schema that
 * copies the users and devices tables and the download tables with their indexes, and adds back
 * the foreign keys among them in the order the migrated schema created them. Shared by the
 * download lock tests and the child process they run (download-deletion.php) as a second
 * PostgreSQL session.
 */
final class DownloadDeletionRace
{
    public const array TABLES = ['users', 'devices', 'offline_downloads', 'download_estimates', 'download_presets'];

    public static function createSchema(Connection $connection, string $schema): void
    {
        // Read under the public search path, so the definitions name the referenced tables
        // unqualified and resolve to the copies once the schema leads the path.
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
            ['tables' => '{' . implode(',', self::TABLES) . '}'],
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

    public static function entityManager(Connection $connection): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfig([
            dirname(__DIR__, 3) . '/src/Auth/Infrastructure/Doctrine/Entity',
            dirname(__DIR__, 3) . '/src/Download/Infrastructure/Doctrine/Entity',
        ], isDevMode: true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);

        return new EntityManager($connection, $config);
    }

    public static function departure(EntityManager $manager): DownloadAccountDeparture
    {
        return new DownloadAccountDeparture(new OfflineDownloadRepository($manager), new DownloadEstimateRepository($manager));
    }

    /**
     * Deletes the account through the production handler, with the download departure and then the
     * given participants.
     */
    public static function delete(EntityManager $manager, string $email, AccountDepartureParticipantInterface ...$after): void
    {
        $users = SuperAdminRemovalRace::users($manager);

        $handler = new DeleteUserHandler(
            new UserLookup($users),
            $users,
            Deletions::in(PartyCreationRace::transaction($manager, null), $manager->getConnection()),
            new SuperAdminContinuity($users),
            self::noLiveConnections(),
            new NullLogger(),
            [self::departure($manager), ...$after],
        );
        RecordingConnection::withoutRecording(static fn () => $handler(new DeleteUserCommand($email)));
    }

    /**
     * Runs the command and answers how it ended: `done` with what it returned, or the database
     * error that failed it.
     *
     * @param \Closure(): mixed $command
     *
     * @return array<string, bool|string>
     */
    public static function outcome(\Closure $command): array
    {
        try {
            $result = $command();
        } catch (DriverException $failure) {
            return ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
        }

        return ['done' => is_bool($result) ? $result : true];
    }

    /**
     * Starts the child session, which runs the command and prints its outcome.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function start(string $schema, string $command, string ...$arguments): array
    {
        $application = 'download_deletion_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the child\'s output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/download-deletion.php', $schema, $application, $command, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the child.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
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
}
