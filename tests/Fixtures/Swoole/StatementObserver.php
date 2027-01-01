<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use SensitiveParameter;

/** Calls a function before each statement of the application's connections: where a request may have to wait. */
final class StatementObserver implements Middleware
{
    /** @var (Closure(): void)|null */
    public static ?Closure $before = null;

    public static function notify(): void
    {
        if (self::$before !== null) {
            (self::$before)();
        }
    }

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver) extends AbstractDriverMiddleware {
            public function connect(
                #[SensitiveParameter]
                array $params,
            ): Connection {
                return new class (parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        return new class (parent::prepare($sql)) extends AbstractStatementMiddleware {
                            public function execute(): Result
                            {
                                StatementObserver::notify();

                                return parent::execute();
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        StatementObserver::notify();

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        StatementObserver::notify();

                        return parent::exec($sql);
                    }
                };
            }
        };
    }
}
