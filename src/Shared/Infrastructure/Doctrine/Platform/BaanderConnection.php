<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;
use Override;
use WeakReference;

/**
 * Closes itself after a ConnectionWaitExceeded too, as Doctrine does after its own ConnectionLost alone: PgBouncer
 * ends the client's connection with that error, and a failed BEGIN would leave the transaction nesting level at one.
 *
 * A transaction whose connection is lost stays a transaction until its caller ends it. Doctrine forgets it with the
 * connection, and the next statement would run on a new one and outside of any transaction. Where the caller goes on
 * after the error of one item, as an import does, the items after it would be committed at once and without the locks
 * that the transaction held. Every statement until then fails with the error that ended the connection.
 *
 * @phpstan-import-type Params from DriverManager
 */
final class BaanderConnection extends Connection
{
    /** What ended the connection inside the transaction that its caller still has to end. */
    private ?DriverException $lost = null;
    /** How many levels of that transaction the caller still has to end. */
    private int $lostLevels = 0;
    /** Whether a BEGIN, COMMIT or ROLLBACK runs. When it fails, its own level does not exist any more for the caller. */
    private bool $changesLevel = false;
    /** Whether the next close() is Doctrine's own after a loss, and not the caller's. */
    private bool $closesAfterLoss = false;

    /** @param Params $params */
    public function __construct(#[\SensitiveParameter] array $params, Driver $driver, ?Configuration $config = null)
    {
        $self = WeakReference::create($this);
        parent::__construct($params, new class($driver, static fn (DriverException $error) => $self->get()?->note($error)) extends AbstractDriverMiddleware {
            /** @param Closure(DriverException): mixed $note */
            public function __construct(private readonly Driver $inner, private readonly Closure $note)
            {
                parent::__construct($inner);
            }

            #[Override]
            public function getExceptionConverter(): ExceptionConverter
            {
                return new readonly class($this->inner->getExceptionConverter(), $this->note) implements ExceptionConverter {
                    /** @param Closure(DriverException): mixed $note */
                    public function __construct(private ExceptionConverter $inner, private Closure $note)
                    {
                    }

                    #[Override]
                    public function convert(Driver\Exception $exception, ?Query $query): DriverException
                    {
                        $converted = $this->inner->convert($exception, $query);
                        ($this->note)($converted);

                        return $converted;
                    }
                };
            }
        }, $config);
    }

    #[Override]
    public function beginTransaction(): void
    {
        $this->assertNotLost();
        $this->changeLevel(parent::beginTransaction(...));
    }

    #[Override]
    public function commit(): void
    {
        if ($this->lost !== null) {
            $lost = $this->lost;
            $this->endLostLevels($this->lostLevels - 1);

            throw $lost;
        }
        $this->changeLevel(parent::commit(...));
    }

    /** The server rolled a lost transaction back itself. */
    #[Override]
    public function rollBack(): void
    {
        if ($this->lost !== null) {
            $this->endLostLevels($this->lostLevels - 1);

            return;
        }
        $this->changeLevel(parent::rollBack(...));
    }

    #[Override]
    public function transactional(Closure $func): mixed
    {
        $outer = $this->getTransactionNestingLevel();
        try {
            return parent::transactional($func);
        } finally {
            // Doctrine does not roll back after a ConnectionLost.
            $this->endLostLevels(min($outer, $this->lostLevels));
        }
    }

    #[Override]
    public function isTransactionActive(): bool
    {
        return $this->getTransactionNestingLevel() > 0;
    }

    #[Override]
    public function getTransactionNestingLevel(): int
    {
        return $this->lost === null ? parent::getTransactionNestingLevel() : $this->lostLevels;
    }

    /** A caller that closes the connection gives up its transaction as well. */
    #[Override]
    public function close(): void
    {
        if (!$this->closesAfterLoss) {
            $this->endLostLevels(0);
        }
        $this->closesAfterLoss = false;
        parent::close();
    }

    #[Override]
    protected function connect(): Driver\Connection
    {
        $this->assertNotLost();

        return parent::connect();
    }

    private function note(DriverException $error): void
    {
        if (!$error instanceof ConnectionLost && !$error instanceof ConnectionWaitExceeded) {
            return;
        }
        $levels = parent::getTransactionNestingLevel() - ($this->changesLevel ? 1 : 0);
        if ($levels > 0) {
            $this->lost = $error;
            $this->lostLevels = $levels;
        }
        parent::close();
        $this->closesAfterLoss = $error instanceof ConnectionLost;
    }

    private function assertNotLost(): void
    {
        if ($this->lost !== null) {
            throw $this->lost;
        }
    }

    private function endLostLevels(int $left): void
    {
        $this->lostLevels = $left;
        if ($left === 0) {
            $this->lost = null;
        }
    }

    /** @param Closure(): void $change */
    private function changeLevel(Closure $change): void
    {
        $this->changesLevel = true;
        try {
            $change();
        } finally {
            $this->changesLevel = false;
        }
    }
}
