<?php

declare(strict_types=1);

namespace App\Tests\Unit\Discovery\Infrastructure\Doctrine\Repository;

use App\Discovery\Domain\ValueObject\PairingCode;
use App\Discovery\Infrastructure\Doctrine\Repository\PairingSessionRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PairingSessionRepositoryTest extends TestCase
{
    public function testLockingASessionOutsideATransactionIsRefusedBeforeAnyStatementRuns(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects(self::never())->method('fetchOne');

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $this->expectException(LogicException::class);

        new PairingSessionRepository($entityManager)->lockByPairingCode(PairingCode::generate());
    }
}
