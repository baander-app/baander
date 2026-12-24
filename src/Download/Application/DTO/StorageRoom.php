<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\QueueReason;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What the download storage limit and the file system leave for one more conversion. */
#[Exclude]
final readonly class StorageRoom
{
    /** The free space that sampling, or going on after the disk filled up, takes at least. */
    public const int WORKING_BYTES = 1024 ** 3;

    /**
     * @param int $inUse the bytes counted against the limit
     * @param int $reserved the part of them reserved by conversions in work, whose files are still growing into the free space
     * @param ?int $freeBytes null when the file system could not be read, which holds nothing back
     */
    public function __construct(
        private int $limit,
        private int $inUse,
        private int $reserved,
        private ?int $freeBytes,
    ) {
    }

    /**
     * What a reservation waits for: a slot when it is admitted, or storage while the limit, the
     * file system or a download queued before it holds it back; the failure when the limit alone
     * cannot hold it.
     *
     * @param int $reservation 0 for a size not yet measured
     * @param int $kept the bytes of its work already on the disk
     */
    public function verdict(int $reservation, int $kept, bool $queueAhead): QueueReason|FailureReason
    {
        return match (true) {
            $reservation > $this->limit => FailureReason::ServerStorageFull,
            $queueAhead, !$this->diskHolds($reservation, $kept) => QueueReason::Storage,
            $reservation > 0 && $this->inUse + $reservation > $this->limit => QueueReason::Storage,
            default => QueueReason::Slot,
        };
    }

    /**
     * Whether the file system could hold a reservation once every file of the download storage is
     * gone. A download it could not wait for that holds no other one back.
     *
     * @param int $stored the bytes the download storage holds
     */
    public function couldHold(int $reservation, int $stored): bool
    {
        return $this->freeBytes === null || $this->freeBytes + $stored >= ($reservation === 0 ? self::WORKING_BYTES : $reservation);
    }

    /** The room left once a conversion with the reservation is admitted. */
    public function admitting(int $reservation): self
    {
        return new self($this->limit, $this->inUse + $reservation, $this->reserved + $reservation, $this->freeBytes);
    }

    private function diskHolds(int $reservation, int $kept): bool
    {
        $needed = $reservation === 0 ? self::WORKING_BYTES : max($reservation - $kept, min($reservation, self::WORKING_BYTES));

        return $this->freeBytes === null || $this->freeBytes - $this->reserved >= $needed;
    }
}
