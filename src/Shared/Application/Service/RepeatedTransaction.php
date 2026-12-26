<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\TransactionPortInterface;

/**
 * Runs a transaction again when the database ended it for a deadlock with another writer.
 *
 * For an operation that cannot lock its rows in the order of every other writer, such as a DELETE
 * whose cascades reach many tables. The operation only reads and writes rows, which the rollback
 * takes back, and loads the entities it changes itself, because the rollback clears the entity
 * manager.
 */
final class RepeatedTransaction
{
    private const int ATTEMPTS = 3;

    /**
     * @template T
     * @param callable(): T $operation
     * @param-immediately-invoked-callable $operation
     * @return T
     *
     * @throws TransactionDeadlockException when every attempt deadlocked
     */
    public static function run(TransactionPortInterface $transaction, callable $operation): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $transaction->run($operation);
            } catch (TransactionDeadlockException $deadlock) {
                if ($attempt === self::ATTEMPTS) {
                    throw $deadlock;
                }
            }
        }
    }
}
