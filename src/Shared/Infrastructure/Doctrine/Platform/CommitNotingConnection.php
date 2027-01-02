<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** Notes in CommittedWork when a transaction that wrote is committed, and when a statement outside of one has written. */
final class CommitNotingConnection extends AbstractConnectionMiddleware
{
    /** The verb decides, so that FOR UPDATE alone is no change. A function that writes is not seen. */
    private const string WRITES = '/^\s*(?:(?:INSERT|UPDATE|DELETE|MERGE)\b|WITH\b.*\b(?:INSERT|DELETE|MERGE|(?<!FOR )(?<!KEY )UPDATE)\b)/is';

    private bool $inTransaction = false;
    private bool $hasWritten = false;

    #[\Override]
    public function prepare(string $sql): Statement
    {
        $statement = parent::prepare($sql);
        if (!$this->writes($sql) || $this->inTransaction) {
            return $statement;
        }

        return new class($statement) extends AbstractStatementMiddleware {
            #[\Override]
            public function execute(): Result
            {
                $result = parent::execute();
                CommittedWork::note();

                return $result;
            }
        };
    }

    #[\Override]
    public function query(string $sql): Result
    {
        $result = parent::query($sql);
        $this->noteOutsideATransaction($sql);

        return $result;
    }

    #[\Override]
    public function exec(string $sql): int|string
    {
        $rows = parent::exec($sql);
        $this->noteOutsideATransaction($sql);

        return $rows;
    }

    #[\Override]
    public function beginTransaction(): void
    {
        parent::beginTransaction();
        $this->inTransaction = true;
        $this->hasWritten = false;
    }

    #[\Override]
    public function commit(): void
    {
        $this->inTransaction = false;
        parent::commit();
        if ($this->hasWritten) {
            CommittedWork::note();
        }
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->inTransaction = false;
        parent::rollBack();
    }

    private function noteOutsideATransaction(string $sql): void
    {
        if ($this->writes($sql) && !$this->inTransaction) {
            CommittedWork::note();
        }
    }

    private function writes(string $sql): bool
    {
        $writes = preg_match(self::WRITES, $sql) === 1;
        $this->hasWritten = $this->hasWritten || $writes;

        return $writes;
    }
}
