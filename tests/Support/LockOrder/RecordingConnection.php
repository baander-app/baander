<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Application\Service\RepeatedTransaction;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderConnection;
use App\Shared\Infrastructure\Doctrine\UniqueConflictRetry;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * Appends each distinct sequence of locking statements to a file of its process. The texts are read after the
 * tests, where the schema is at hand.
 */
final class RecordingConnection extends AbstractConnectionMiddleware
{
    /** Classes that run a transaction for the class that calls them, beside every implementation of the port. */
    private const array RUNNERS = [UniqueConflictRetry::class, RepeatedTransaction::class, DeletionTransaction::class, BaanderConnection::class];

    /** @var array<string, true> the records this process has written, by directory and digest */
    private static array $written = [];

    private static bool $paused = false;

    /** The method that opened the transaction, or null outside the application's transactions. */
    private ?string $opener = null;

    /** @var array<string, array{string, list<string>}> in the order of their first execution */
    private array $statements = [];

    private NewRows $new;

    /** @var array<string, array{int, NewRows}> the number of statements before each open savepoint and the rows inserted by then */
    private array $savepoints = [];

    public function __construct(Connection $connection, private readonly string $directory)
    {
        parent::__construct($connection);
        $this->new = new NewRows();
    }

    /**
     * Runs a handler that a test put together without everything it has in the application, so its transaction
     * takes the locks of what is missing later or not at all.
     *
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    public static function withoutRecording(\Closure $operation): mixed
    {
        self::$paused = true;
        try {
            return $operation();
        } finally {
            self::$paused = false;
        }
    }

    #[\Override]
    public function prepare(string $sql): Statement
    {
        $statement = parent::prepare($sql);

        return StatementReader::locksRows($sql) ? new class($statement, fn (array $values) => $this->record($sql, $values)) extends AbstractStatementMiddleware {
            /** @var array<int|string, mixed> */
            private array $values = [];

            /** @param \Closure(array<int|string, mixed>): void $record */
            public function __construct(Statement $statement, private readonly \Closure $record)
            {
                parent::__construct($statement);
            }

            #[\Override]
            public function bindValue(int|string $param, mixed $value, ParameterType $type): void
            {
                $this->values[$param] = $value;
                parent::bindValue($param, $value, $type);
            }

            #[\Override]
            public function execute(): Result
            {
                ($this->record)($this->values);

                return parent::execute();
            }
        } : $statement;
    }

    #[\Override]
    public function query(string $sql): Result
    {
        $this->record($sql);

        return parent::query($sql);
    }

    #[\Override]
    public function exec(string $sql): int|string
    {
        if (preg_match('/^(ROLLBACK TO )?SAVEPOINT (\w+)$/', $sql, $savepoint) === 1) {
            $this->savepoint($savepoint[2], $savepoint[1] !== '');
        }
        if ($this->opener === null && !self::$paused && StatementReader::locksRows($sql) && self::opener() !== null && StatementReader::isTransaction($sql)) {
            $this->start();
            $this->record($sql);
            $this->finish();
        } else {
            $this->record($sql);
        }

        return parent::exec($sql);
    }

    #[\Override]
    public function beginTransaction(): void
    {
        parent::beginTransaction();
        $this->start();
    }

    private function start(): void
    {
        $this->opener = self::$paused ? null : self::opener();
        $this->statements = [];
        $this->new = new NewRows();
        $this->savepoints = [];
    }

    #[\Override]
    public function commit(): void
    {
        $this->finish();
        parent::commit();
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->finish();
        parent::rollBack();
    }

    /** @param array<int|string, mixed> $values by parameter */
    private function record(string $sql, array $values = []): void
    {
        if ($this->opener === null || !StatementReader::locksRows($sql)) {
            return;
        }
        $new = $this->new->named($sql, $values);
        $this->statements[implode(',', $new) . ' ' . $sql] ??= [$sql, $new];
    }

    /** A rollback to a savepoint releases the row locks taken since, which the transaction held together until then. */
    private function savepoint(string $name, bool $rollBack): void
    {
        if (!$rollBack) {
            $this->savepoints[$name] = [count($this->statements), clone $this->new];

            return;
        }
        $this->write();
        [$kept, $new] = $this->savepoints[$name] ?? [0, new NewRows()];
        $this->statements = array_slice($this->statements, 0, $kept, true);
        $this->new = clone $new;
    }

    private function finish(): void
    {
        $this->write();
        $this->opener = null;
        $this->statements = [];
    }

    private function write(): void
    {
        if ($this->opener === null || $this->statements === []) {
            return;
        }
        $line = json_encode(['opener' => $this->opener, 'statements' => array_values($this->statements)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $key = $this->directory . ':' . hash('xxh128', $line);
        if (!isset(self::$written[$key])) {
            self::$written[$key] = true;
            file_put_contents($this->directory . '/' . getmypid() . '.jsonl', $line . "\n", FILE_APPEND);
        }
    }

    /**
     * The innermost method of the application on the stack, or null when a test opened the transaction. Two methods
     * can send the same statements, and an accepted conflict names the method, so every transaction looks it up.
     * A repository's transaction is named after the method that called the repository, if a test did not.
     */
    private static function opener(): ?string
    {
        $opener = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? null;
            // Functions such as array_map() have no class.
            if ($class === null || $class === self::class) {
                continue;
            }
            // A test's own implementation of the port runs the transaction of the class that calls it too.
            if (in_array($class, self::RUNNERS, true) || is_subclass_of($class, TransactionPortInterface::class)) {
                continue;
            }
            if (!str_starts_with($class, 'App\\') || str_starts_with($class, 'App\\Tests\\')) {
                if ($opener !== null || str_starts_with($class, 'App\\Tests\\')) {
                    return $opener;
                }
                continue;
            }

            // A closure is named after its place: {closure:App\Handler::__invoke():12}.
            $opener = $class . '::' . (preg_match('/^\{closure:.*?::(\w+)\(\)/', $frame['function'], $match) === 1 ? $match[1] : $frame['function']);
            if (!str_ends_with($class, 'Repository')) {
                return $opener;
            }
        }

        return $opener;
    }
}
