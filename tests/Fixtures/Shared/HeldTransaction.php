<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use App\Shared\Application\Port\TransactionPortInterface;
use Doctrine\ORM\EntityManagerInterface;

/** Lets a test look around while a transaction holds everything that it locks. */
final class HeldTransaction implements TransactionPortInterface
{
    /** @var (\Closure(): void)|null */
    public ?\Closure $look = null;

    /** @var (\Closure(): void)|null */
    public ?\Closure $between = null;

    public function __construct(private readonly TransactionPortInterface $transaction, private readonly EntityManagerInterface $manager)
    {
    }

    public function run(callable $operation): mixed
    {
        $connection = $this->manager->getConnection();
        $outcome = $this->transaction->run(function () use ($operation, $connection): mixed {
            $result = $operation();
            if ($this->look !== null && $connection->getTransactionNestingLevel() === 1) {
                $this->manager->flush();
                if ($connection->fetchOne('SELECT pg_current_xact_id_if_assigned()') !== null) {
                    ($this->look)();
                }
            }

            return $result;
        });
        if ($this->between !== null && !$connection->isTransactionActive()) {
            ($this->between)();
        }

        return $outcome;
    }
}
