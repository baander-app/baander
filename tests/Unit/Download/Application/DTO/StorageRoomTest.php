<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\DTO;

use App\Download\Application\DTO\StorageRoom;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\QueueReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageRoomTest extends TestCase
{
    private const int GB = 1024 ** 3;

    private const int LIMIT = 100;

    /** @return iterable<string, array{int, int, ?int, bool, QueueReason|FailureReason}> the reservation, the storage in use, the free space, whether a download waits for storage ahead, and the verdict; sizes in GB */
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
        yield 'a size not yet measured over a full limit' => [0, 150, 1, false, QueueReason::Slot];
        yield 'a size not yet measured without room for its samples' => [0, 0, 0, false, QueueReason::Storage];
        yield 'a size not yet measured behind a waiting download' => [0, 0, 1_000, true, QueueReason::Storage];
    }

    #[DataProvider('verdicts')]
    public function testAReservationIsAdmittedOnlyWhenTheLimitAndTheDiskHoldItInQueueOrder(int $reservation, int $inUse, ?int $free, bool $queueAhead, QueueReason|FailureReason $verdict): void
    {
        $room = new StorageRoom(self::LIMIT * self::GB, $inUse * self::GB, 0, $free === null ? null : $free * self::GB);

        self::assertSame($verdict, $room->verdict($reservation * self::GB, 0, $queueAhead));
    }

    public function testTheFreeSpaceOfTheConversionsInWorkIsNotPromisedAgain(): void
    {
        $room = new StorageRoom(self::LIMIT * self::GB, 10 * self::GB, 10 * self::GB, 30 * self::GB);

        self::assertSame(QueueReason::Slot, $room->verdict(20 * self::GB, 0, false));
        self::assertSame(QueueReason::Storage, $room->verdict(20 * self::GB + 1, 0, false));
        self::assertSame(QueueReason::Storage, $room->admitting(15 * self::GB)->verdict(6 * self::GB, 0, false));
        self::assertSame(QueueReason::Slot, $room->admitting(15 * self::GB)->verdict(5 * self::GB, 0, false));
    }

    public function testTheFileSystemCouldHoldWhatItsFreeSpaceAndTheDownloadStorageMakeUp(): void
    {
        $room = new StorageRoom(self::LIMIT * self::GB, 60 * self::GB, 40 * self::GB, 10 * self::GB);

        self::assertTrue($room->couldHold(30 * self::GB, 20 * self::GB));
        self::assertFalse($room->couldHold(30 * self::GB + 1, 20 * self::GB));
        self::assertTrue(new StorageRoom(self::LIMIT * self::GB, 0, 0, null)->couldHold(90 * self::GB, 0));
    }

    public function testASizeNotYetMeasuredCouldBeHeldWhereItsSamplesFit(): void
    {
        self::assertTrue(new StorageRoom(self::LIMIT * self::GB, 0, 0, self::GB)->couldHold(0, 0));
        self::assertFalse(new StorageRoom(self::LIMIT * self::GB, 0, 0, self::GB - 2)->couldHold(0, 1));
    }

    public function testAdmittedReservationsFillTheLimit(): void
    {
        $room = new StorageRoom(self::LIMIT * self::GB, 0, 0, null)->admitting(60 * self::GB);

        self::assertSame(QueueReason::Slot, $room->verdict(40 * self::GB, 0, false));
        self::assertSame(QueueReason::Storage, $room->verdict(41 * self::GB, 0, false));
    }

    public function testADownloadNeedsRoomOnlyForWhatItsWorkHasNotWrittenButAlwaysSome(): void
    {
        $room = new StorageRoom(self::LIMIT * self::GB, 0, 0, 5 * self::GB);

        self::assertSame(QueueReason::Slot, $room->verdict(20 * self::GB, 15 * self::GB, false));
        self::assertSame(QueueReason::Storage, $room->verdict(20 * self::GB, 14 * self::GB, false));
        self::assertSame(QueueReason::Storage, new StorageRoom(self::LIMIT * self::GB, 0, 0, self::GB - 1)->verdict(20 * self::GB, 20 * self::GB, false));
    }
}
