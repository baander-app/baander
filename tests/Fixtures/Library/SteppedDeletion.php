<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Library;

use App\Shared\Application\Port\TransactionPortInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stops each transaction of a deletion that wrote or locked a row before its commit, with everything it holds, for as
 * long as the test holds the advisory lock whose key it put into the environment.
 */
final readonly class SteppedDeletion implements TransactionPortInterface
{
    public const string GATE = 'TITLE_RACE_GATE';

    public function __construct(private TransactionPortInterface $transaction, private EntityManagerInterface $manager)
    {
    }

    public function run(callable $operation): mixed
    {
        $gate = getenv(self::GATE);

        return $gate === false ? $this->transaction->run($operation) : $this->transaction->run(function () use ($operation, $gate): mixed {
            $result = $operation();
            $this->manager->flush();
            $connection = $this->manager->getConnection();
            if ($connection->fetchOne('SELECT pg_current_xact_id_if_assigned()') !== null) {
                $connection->executeStatement('SET LOCAL lock_timeout = 0');
                $connection->executeStatement('SET LOCAL statement_timeout = 0');
                $connection->executeQuery('SELECT pg_advisory_xact_lock_shared(CAST(? AS bigint))', [$gate])->free();
            }

            return $result;
        });
    }
}
