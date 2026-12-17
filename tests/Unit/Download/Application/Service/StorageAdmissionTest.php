<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\Service;

use App\Download\Application\Service\StorageAdmission;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\QueueReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageAdmissionTest extends TestCase
{
    private const int LIMIT = 100;

    /** @return iterable<string, array{int, int, ?int, bool, QueueReason|FailureReason}> the reservation, the storage in use, the free space, whether a download waits for storage ahead, and the verdict */
    public static function verdicts(): iterable
    {
        yield 'room under the limit and on the disk' => [60, 40, 1_000, false, QueueReason::Slot];
        yield 'the limit exactly filled' => [60, 40, 60, false, QueueReason::Slot];
        yield 'over the limit by the storage in use' => [61, 40, 1_000, false, QueueReason::Storage];
        yield 'the disk holds less than the reservation' => [60, 0, 59, false, QueueReason::Storage];
        yield 'free space unknown' => [60, 40, null, false, QueueReason::Slot];
        yield 'a download waits for storage ahead' => [1, 0, 1_000, true, QueueReason::Storage];
        yield 'the reservation alone exceeds the limit' => [101, 0, 1_000, false, FailureReason::ServerStorageFull];
        yield 'the reservation alone exceeds the limit behind a waiting download' => [101, 0, 1_000, true, FailureReason::ServerStorageFull];
        yield 'a size not yet measured over a full limit' => [0, 150, 0, false, QueueReason::Slot];
        yield 'a size not yet measured behind a waiting download' => [0, 0, 1_000, true, QueueReason::Storage];
    }

    #[DataProvider('verdicts')]
    public function testAReservationIsAdmittedOnlyWhenTheLimitAndTheDiskHoldItInQueueOrder(int $reservation, int $inUse, ?int $free, bool $queueAhead, QueueReason|FailureReason $verdict): void
    {
        self::assertSame($verdict, StorageAdmission::verdict($reservation, self::LIMIT, $inUse, $free, $queueAhead));
    }
}
