<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\SpokenAudio\Application\DTO\EpisodeToFetch;
use App\SpokenAudio\Application\DTO\FetchedPart;
use App\SpokenAudio\Application\Exception\FileRefusedException;
use App\SpokenAudio\Application\Port\EpisodeFilesInterface;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Application\Port\EpisodeSourceInterface;
use App\SpokenAudio\Domain\ValueObject\FileFailure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Fetches one file after the other. A turn on a file ends after a while, so that neither a long file nor a slow
 * publisher holds up the others, and the next turn on it goes on where it was.
 */
final readonly class EpisodeFetching
{
    private const float SECONDS = 45;

    /** For a file of which its publisher sends no parts. It is less than the time for which a round is held. */
    private const float SECONDS_IN_ONE_GO = 720;

    /** A turn that brings less was in vain. */
    private const int LEAST_BYTES = 1024 ** 2;

    public function __construct(
        private EpisodeQueueInterface $queue,
        private EpisodeSourceInterface $source,
        private EpisodeFilesInterface $files,
        private EpisodeStorage $storage,
        private EpisodeArrival $arrival,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param callable(): void $checkpoint called about once a second; what it throws ends the turn
     *
     * @return bool whether another turn is to follow
     */
    public function turn(callable $checkpoint): bool
    {
        $turn = $this->queue->begin($this->clock->now());
        if ($turn === null) {
            return false;
        }
        if ($this->files->find($turn->library, $turn->publicId) !== null) {
            $this->arrive($turn);

            return true;
        }
        $room = $this->storage->roomFor($turn);
        if ($room === null) {
            $this->fail($turn, FileFailure::StorageFull, isForGood: true);

            return false;
        }
        if ($room === 0) {
            $this->fail($turn, FileFailure::TooLarge, isForGood: true);

            return true;
        }
        try {
            $part = $this->source->fetch(
                $turn,
                $this->files->partOf($turn->library, $turn->publicId),
                $room,
                $turn->isUndivided ? self::SECONDS_IN_ONE_GO : self::SECONDS,
                function (int $bytes) use ($turn, $checkpoint): void {
                    $this->queue->progress($turn, $bytes);
                    $checkpoint();
                },
            );
        } catch (FileRefusedException $refused) {
            $this->fail($turn, $refused->reason, isForGood: !$refused->reason->isPassing());

            return true;
        }
        if ($part->isComplete) {
            $this->arrive($turn);
        } else {
            $this->pause($turn, $part);
        }

        return true;
    }

    private function arrive(EpisodeToFetch $turn): void
    {
        try {
            $isAudio = $this->arrival->file($turn);
        } catch (Throwable $failure) {
            // Such as a disk that does not answer. The file is there, and the next turn files it.
            $this->logger->error('The file of an episode could not be filed.', ['episode' => $turn->publicId->toString(), 'exception' => $failure]);
            $this->queue->fail($turn, FileFailure::NotAudio, isForGood: false);

            return;
        }
        if (!$isAudio) {
            $this->fail($turn, FileFailure::NotAudio, isForGood: true);
        }
    }

    private function pause(EpisodeToFetch $turn, FetchedPart $part): void
    {
        $gained = $part->beganAnew ? $part->bytes : $part->bytes - $turn->partBytes;
        $isInVain = $gained < self::LEAST_BYTES || $turn->isUndivided;
        if (!$this->queue->pause($turn, $part->part, $part->bytes, $part->beganAnew, $isInVain)) {
            $this->files->dropPart($turn->library, $turn->publicId);
        }
    }

    private function fail(EpisodeToFetch $turn, FileFailure $reason, bool $isForGood): void
    {
        $this->logger->notice('The file of an episode could not be fetched.', ['episode' => $turn->publicId->toString(), 'reason' => $reason->value]);
        if (!$this->queue->fail($turn, $reason, $isForGood)) {
            $this->files->dropPart($turn->library, $turn->publicId);
        }
    }
}
