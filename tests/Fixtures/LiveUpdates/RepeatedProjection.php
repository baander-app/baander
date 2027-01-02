<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\LiveUpdates;

use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveChangeProjector;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Runs the projector as the server does, which calls it again on its timer when a busy machine took longer than its
 * limits. A test that is about these limits calls the projector itself.
 */
final class RepeatedProjection
{
    private const float SECONDS = 60.0;

    /** @return int how many rows of the inbox one projection folded */
    public static function run(Connection $connection): int
    {
        // The projector closes its connection when it fails, and the next session begins with the server's settings.
        [$searchPath, $timeZone] = $connection->fetchNumeric("SELECT current_setting('search_path'), current_setting('TimeZone')") ?: throw new \LogicException('A session has settings.');
        $end = microtime(true) + self::SECONDS;
        while (true) {
            try {
                return new DoctrineLiveChangeProjector($connection)->project();
            } catch (DriverException $error) {
                $connection->executeQuery("SELECT set_config('search_path', ?, false), set_config('TimeZone', ?, false)", [$searchPath, $timeZone])->free();
                if (!self::isLimit($error) || microtime(true) > $end) {
                    throw $error;
                }
            }
        }
    }

    /** PostgreSQL closes the connection after transaction_timeout, and libpq often reports that loss without a state. */
    private static function isLimit(DriverException $error): bool
    {
        return in_array($error->getSQLState(), ['57014', '25P04'], true) || str_contains($error->getMessage(), 'due to transaction timeout');
    }
}
