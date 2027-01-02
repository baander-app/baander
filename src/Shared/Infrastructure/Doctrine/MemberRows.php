<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** Locks and deletes what an account has in one table, in parts. SQL, so that no row is loaded. */
final readonly class MemberRows
{
    /**
     * @param string $table a table with the column user_id, which an index leads
     * @param string $key   tells the rows of one account apart
     * @param string $order in which others lock several rows of the table
     */
    public function __construct(
        private Connection $connection,
        private string $table,
        private string $key = 'id',
        private string $order = '',
    ) {
    }

    /** @return (\Closure(): void)|null deletes the next rows, which are locked; null when there are none */
    public function lockSome(Uuid $userId, int $most): ?\Closure
    {
        // Without a lock, so that a part locks no row of a table in which the account has nothing left.
        $keys = $this->connection->fetchFirstColumn(
            "SELECT {$this->key} FROM {$this->table} WHERE user_id = :user LIMIT :most",
            ['user' => $userId->toString(), 'most' => $most],
            ['most' => Types::INTEGER],
        );
        if ($keys === []) {
            return null;
        }
        $order = $this->order === '' ? $this->key : $this->order;
        $these = "FROM {$this->table} WHERE user_id = :user AND {$this->key} IN (:keys)";
        $parameters = ['user' => $userId->toString(), 'keys' => $keys];
        $types = ['keys' => ArrayParameterType::STRING];
        $this->connection->executeQuery("SELECT 1 {$these} ORDER BY {$order} FOR UPDATE", $parameters, $types)->free();

        return function () use ($these, $parameters, $types): void {
            $this->connection->executeStatement("DELETE {$these}", $parameters, $types);
        };
    }
}
