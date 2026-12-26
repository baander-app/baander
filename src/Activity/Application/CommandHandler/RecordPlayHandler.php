<?php

declare(strict_types=1);

namespace App\Activity\Application\CommandHandler;

use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Application\Port\MovieActivityWritePortInterface;
use App\Activity\Application\Port\SongPlayRowsInterface;
use App\Activity\Domain\Model\MediaActivity;
use App\Activity\Domain\Repository\MediaActivityRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Adds a play to the member's one row of the song or movie, so that plays recorded at the same time
 * all count. A play that is sent again finds its id on that row, under the same lock, and changes nothing.
 */
final class RecordPlayHandler
{
    /** Each attempt after the first needs another session to store the member's row, and a merge or deletion to take it away. */
    private const int ATTEMPTS = 3;

    public function __construct(
        private readonly MediaActivityRepositoryInterface $activityRepository,
        private readonly SongPlayRowsInterface $songPlays,
        private readonly MovieActivityWritePortInterface $movieWrites,
        private readonly TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @throws NotFoundException   when the song no longer exists
     * @throws MemberGoneException when the member of a song's play no longer exists
     */
    #[AsMessageHandler]
    public function __invoke(RecordPlayCommand $command): MediaActivity
    {
        $song = $command->getSongId();
        if ($song !== null) {
            return $this->transaction->run(fn (): MediaActivity => $this->recordSong($command, $song));
        }
        $movie = $command->getMovieId() ?? throw new \InvalidArgumentException('A play names a song or a movie.');

        return $this->movieWrites->run($command->getUserId(), $movie, fn (): MediaActivity => $this->recordMovie($command, $movie));
    }

    private function recordSong(RecordPlayCommand $command, Uuid $song): MediaActivity
    {
        $member = $command->getUserId();
        for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
            $activity = $this->songPlays->lock($song, [$member])[$member->toString()] ?? null;
            if ($activity !== null) {
                return $this->raise($activity, $command);
            }
            $stored = self::firstPlay($command) |> $this->songPlays->insertUnlessStored(...);
            if ($stored !== null) {
                return $stored;
            }
        }

        throw new \RuntimeException(sprintf('The play row of song "%s" changed under each of %d attempts.', $song->toString(), self::ATTEMPTS));
    }

    /** The caller holds the lock that makes the member's plays of the movie take turns. */
    private function recordMovie(RecordPlayCommand $command, Uuid $movie): MediaActivity
    {
        $activity = $this->activityRepository->findForMovie($command->getUserId(), $movie);
        if ($activity !== null) {
            return $this->raise($activity, $command);
        }
        $activity = self::firstPlay($command);
        $this->activityRepository->save($activity);

        return $activity;
    }

    private function raise(MediaActivity $activity, RecordPlayCommand $command): MediaActivity
    {
        $playId = $command->getPlayId();
        if ($playId !== null && $activity->hasCounted($playId)) {
            return $activity;
        }
        $activity->recordPlay($command->getPlatform(), $command->getPlayer(), $command->getPlayedAt(), $playId);
        $this->activityRepository->save($activity);

        return $activity;
    }

    private static function firstPlay(RecordPlayCommand $command): MediaActivity
    {
        $activity = MediaActivity::create(
            $command->getUserId(),
            'play',
            $command->getSongId(),
            $command->getAlbumId(),
            $command->getArtistId(),
            $command->getMovieId(),
        );
        $activity->recordPlay($command->getPlatform(), $command->getPlayer(), $command->getPlayedAt(), $command->getPlayId());

        return $activity;
    }
}
