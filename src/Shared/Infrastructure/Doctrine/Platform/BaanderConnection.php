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
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;
use WeakReference;

/**
 * Closes itself after a ConnectionWaitExceeded too, as Doctrine does after its own ConnectionLost alone: PgBouncer
 * ends the client's connection with that error, and a failed BEGIN would leave the transaction nesting level at one.
 *
 * @phpstan-import-type Params from DriverManager
 */
final class BaanderConnection extends Connection
{
    /** @param Params $params */
    public function __construct(#[\SensitiveParameter] array $params, Driver $driver, ?Configuration $config = null)
    {
        $self = WeakReference::create($this);
        parent::__construct($params, new class($driver, static fn () => $self->get()?->close()) extends AbstractDriverMiddleware {
            /** @param Closure(): mixed $close */
            public function __construct(private readonly Driver $inner, private readonly Closure $close)
            {
                parent::__construct($inner);
            }

            #[\Override]
            public function getExceptionConverter(): ExceptionConverter
            {
                return new readonly class($this->inner->getExceptionConverter(), $this->close) implements ExceptionConverter {
                    /** @param Closure(): mixed $close */
                    public function __construct(private ExceptionConverter $inner, private Closure $close)
                    {
                    }

                    #[\Override]
                    public function convert(Driver\Exception $exception, ?Query $query): DriverException
                    {
                        $converted = $this->inner->convert($exception, $query);
                        if ($converted instanceof ConnectionWaitExceeded) {
                            ($this->close)();
                        }

                        return $converted;
                    }
                };
            }
        }, $config);
    }
}
