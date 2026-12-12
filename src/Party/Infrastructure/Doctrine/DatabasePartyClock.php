<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Party\Application\Port\PartyClockPortInterface;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** clock_timestamp() rather than now(): now() is the transaction's start, which a long turn would lag behind. */
final readonly class DatabasePartyClock implements PartyClockPortInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function now(): DateTimeImmutable
    {
        $instant = $this->connection->convertToPHPValue(
            $this->connection->fetchOne('SELECT clock_timestamp()'),
            Types::DATETIME_IMMUTABLE,
        );

        return $instant instanceof DateTimeImmutable ? $instant : throw new \UnexpectedValueException('The database answered no instant.');
    }
}
