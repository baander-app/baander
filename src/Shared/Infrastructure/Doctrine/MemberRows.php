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
        $order = $this->order === '' ? $this->key : $this->order;
        $of = ['user' => $userId->toString()];
        // The sort stands above the limit, which would otherwise read and sort all rows for each part.
        $keys = $this->connection->fetchFirstColumn(
            "SELECT {$this->key} FROM {$this->table} WHERE user_id = :user"
            . " AND {$this->key} IN (SELECT {$this->key} FROM {$this->table} WHERE user_id = :user LIMIT :most) ORDER BY {$order} FOR UPDATE",
            [...$of, 'most' => $most],
            ['most' => Types::INTEGER],
        );

        return $keys === [] ? null : function () use ($of, $keys): void {
            $this->connection->executeStatement(
                "DELETE FROM {$this->table} WHERE user_id = :user AND {$this->key} IN (:keys)",
                [...$of, 'keys' => $keys],
                ['keys' => ArrayParameterType::STRING],
            );
        };
    }
}
