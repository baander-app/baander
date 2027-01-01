<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;
use App\SpokenAudio\Domain\ValueObject\ListeningPlace;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/** Decides whether a place that a device reports starts a book or an episode, moves the member on in it, or finishes it. */
final readonly class ListeningProgress
{
    /** An item is started once its first 30 seconds were played, so that a glance leaves no trace. */
    private const int STARTED = 30_000;

    /** An item is finished in its last minute, where the credits are read. */
    private const int CREDITS = 60_000;

    public function __construct(
        private ListeningPositionStoreInterface $positions,
        private ClockInterface $clock,
    ) {}

    /**
     * @param string $file the public ID of a file in the timeline
     *
     * @return bool false when the timeline does not have the file
     */
    public function report(Uuid $member, ListenedItem $item, BookTimeline $timeline, string $file, int $offset, DateTimeImmutable $observedAt): bool
    {
        if ($offset < 0) {
            throw new InvalidInputException('A place in a file counts from its beginning.');
        }
        $time = $timeline->timeOf($file, $offset);
        if ($time === null) {
            return false;
        }
        // A device whose clock runs ahead would otherwise outdo every later report of the others.
        $observedAt = min($observedAt, $this->clock->now());
        $length = $timeline->length();
        $isStarted = $time >= min(self::STARTED, $length);
        // Of an episode whose file is not here, nobody may know the length, and so not its last minute.
        if ($isStarted && $length > 0 && $length - $time <= self::CREDITS) {
            $this->positions->finish($member, $item, $observedAt);
        } else {
            $this->positions->record($member, $item, new ListeningPlace($file, min($offset, $timeline->files()[$file]), $time), $observedAt, $isStarted);
        }

        return true;
    }

    /** @param bool $finished false forgets the place too */
    public function mark(Uuid $member, ListenedItem $item, bool $finished): void
    {
        $now = $this->clock->now();
        if ($finished) {
            $this->positions->finish($member, $item, $now);
        } else {
            $this->positions->reset($member, $item, $now);
        }
    }
}
