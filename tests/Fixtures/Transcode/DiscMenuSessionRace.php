<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;

/**
 * The production disc menu session store over one PostgreSQL session, shared by the store's
 * integration tests and the contender they run in a child process (disc-menu-session-claim.php).
 */
final class DiscMenuSessionRace
{
    public static function store(Connection $connection): DiscMenuSessionStore
    {
        CustomTypesRegistrar::register();
        $config = ORMSetup::createAttributeMetadataConfig([
            dirname(__DIR__, 3) . '/src/Transcode/Infrastructure/Doctrine/Entity',
        ], isDevMode: true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);

        return new DiscMenuSessionStore(new EntityManager($connection, $config));
    }

    /** @return array{process: resource, output: resource, application: string} */
    public static function start(string $schema, string $sessionId, string $token): array
    {
        $application = 'disc_menu_claim_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create claim contender output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/disc-menu-session-claim.php', $schema, $application, $sessionId, $token],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start claim contender.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }
}
