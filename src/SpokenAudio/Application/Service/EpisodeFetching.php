<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Application\JobCancelledException;
use App\SpokenAudio\Application\DTO\EpisodeToFetch;
use App\SpokenAudio\Application\DTO\FetchedPart;
use App\SpokenAudio\Application\DTO\TurnEnd;
use App\SpokenAudio\Application\Exception\FileRefusedException;
use App\SpokenAudio\Application\Port\EpisodeFilesInterface;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Application\Port\EpisodeSourceInterface;
use App\SpokenAudio\Application\Settings\PodcastLimits;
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

    /** @param callable(): void $checkpoint called about once a second; the cancellation that it throws ends the turn */
    public function turn(callable $checkpoint): TurnEnd
    {
        $turn = $this->queue->begin($this->clock->now());
        if ($turn === null) {
            return TurnEnd::Nothing;
        }
        try {
            return $this->files->alone($turn->library, fn (): TurnEnd => $this->work($turn, $checkpoint)) ?? TurnEnd::Busy;
        } catch (JobCancelledException $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            // Such as a folder that cannot be written. Without an attempt that counts, the turn would come again for ever.
            $this->logger->error('The file of an episode could not be stored.', ['episode' => $turn->publicId->toString(), 'exception' => $failure]);
            $this->fail($turn, FileFailure::NoAnswer, isForGood: false);

            return TurnEnd::Next;
        }
    }

    /** @param callable(): void $checkpoint */
    private function work(EpisodeToFetch $turn, callable $checkpoint): TurnEnd
    {
        if ($this->files->find($turn->library, $turn->publicId) !== null) {
            $this->arrive($turn);

            return TurnEnd::Next;
        }
        $room = $this->storage->roomFor($turn);
        if ($room === null || $room === 0) {
            $this->fail($turn, $room === null ? FileFailure::StorageFull : FileFailure::TooLarge, isForGood: true);

            return $room === null ? TurnEnd::NoRoom : TurnEnd::Next;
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
            $this->refuse($turn, $refused, $room);

            return TurnEnd::Next;
        }
        if ($part->isComplete) {
            $this->arrive($turn);
        } else {
            $this->pause($turn, $part);
        }

        return TurnEnd::Next;
    }

    /** @param int $room the bytes that the file could have */
    private function refuse(EpisodeToFetch $turn, FileRefusedException $refused, int $room): void
    {
        if ($refused->reason === FileFailure::TooLarge && max($room, $refused->size ?? 0) < PodcastLimits::FILE_BYTES) {
            // Publishers insert advertisements, and many feeds state a size of nothing. The next turn makes more room.
            $this->files->drop($turn->library, [$turn->publicId->toString()]);
            $this->queue->resize($turn, max($refused->size ?? 0, $room * 2));
        } else {
            $this->fail($turn, $refused->reason, isForGood: !$refused->reason->isPassing());
        }
    }

    /** What fails here leaves the file, and the next turn files it. */
    private function arrive(EpisodeToFetch $turn): void
    {
        if (!$this->arrival->file($turn)) {
            $this->fail($turn, FileFailure::NotAudio, isForGood: true);
        }
    }

    private function pause(EpisodeToFetch $turn, FetchedPart $part): void
    {
        $gained = $part->beganAnew ? $part->bytes : $part->bytes - $turn->partBytes;
        $isInVain = $gained < self::LEAST_BYTES || $turn->isUndivided;
        $this->queue->pause($turn, $part->part, $part->bytes, $part->beganAnew, $isInVain);
        $this->dropWhatIsOfNoUse($turn);
    }

    private function fail(EpisodeToFetch $turn, FileFailure $reason, bool $isForGood): void
    {
        $this->logger->notice('The file of an episode could not be fetched.', ['episode' => $turn->publicId->toString(), 'reason' => $reason->value]);
        $this->queue->fail($turn, $reason, $isForGood);
        $this->dropWhatIsOfNoUse($turn);
    }

    /** Asks the queue, because the file can be kept although something failed after it was filed. */
    private function dropWhatIsOfNoUse(EpisodeToFetch $turn): void
    {
        $this->files->drop($turn->library, $this->queue->withoutFile([$turn->publicId->toString()]));
    }
}
