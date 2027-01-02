<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\WorkerLeaseCheck;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The end of the local authority to the tenth of a second, which a real database does not allow. */
final class WorkerLeaseCheckTest extends TestCase
{
    private float $now = 1000.0;
    private ?float $remaining;

    /** The last one is what a database says whose clock somebody set back. No lease is granted for longer than 30 seconds. */
    #[TestWith([20.0, 1019.9])]
    #[TestWith([30.0, 1029.9])]
    #[TestWith([3600.0, 1029.9])]
    public function testAuthorityEndsATenthOfASecondBeforeTheLeaseCan(float $remaining, float $end): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isAutoCommit')->willReturn(true);
        $connection->method('fetchAssociative')->willReturnCallback(fn (): array => $this->remaining === null
            ? throw new DriverException(new class('The fixture failed.', '57014') extends AbstractException {}, null)
            : ['epoch' => 1, 'remaining' => (string) $this->remaining]);
        $check = new WorkerLeaseCheck($connection, new DeploymentLease('baander.app', str_repeat('a', 32), 1), 'Denied.', clock: fn (): float => $this->now);
        $this->remaining = $remaining;
        $check->assertActive();

        $this->remaining = null;
        $this->now = $end - 0.001;
        $check->assertActive();
        $this->now = $end;
        $this->expectException(DriverException::class);
        $check->assertActive();
    }
}
