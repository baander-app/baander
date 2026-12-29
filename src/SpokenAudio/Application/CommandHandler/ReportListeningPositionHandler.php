<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Command\ReportListeningPositionCommand;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListeningPlace;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ReportListeningPositionHandler
{
    /** A book is started once its first 30 seconds were played, so that a glance leaves no trace. */
    private const int STARTED = 30_000;

    /** A book is finished in its last minute, where the credits are read. */
    private const int CREDITS = 60_000;

    public function __construct(
        private ListeningChange $change,
        private ListeningPositionStoreInterface $positions,
        private ClockInterface $clock,
    ) {}

    #[AsMessageHandler]
    public function __invoke(ReportListeningPositionCommand $command): ListeningState
    {
        if ($command->offset < 0) {
            throw new InvalidInputException('A place in a file counts from its beginning.');
        }
        // A device whose clock runs ahead would otherwise outdo every later report of the others.
        $observedAt = min($command->observedAt, $this->clock->now());

        return $this->change->of($command->member, $command->book, $command->scope, function (Uuid $book, BookTimeline $timeline) use ($command, $observedAt): void {
            $file = $command->file->toString();
            $time = $timeline->timeOf($file, $command->offset) ?? throw AudiobookNotFoundException::file($command->file);
            $length = $timeline->length();
            $isStarted = $time >= min(self::STARTED, $length);
            if ($isStarted && $length - $time <= self::CREDITS) {
                $this->positions->finish($command->member, $book, $observedAt);
            } else {
                $offset = min($command->offset, $timeline->files()[$file]);
                $this->positions->record($command->member, $book, new ListeningPlace($file, $offset, $time), $observedAt, $isStarted);
            }
        });
    }
}
