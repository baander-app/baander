<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\KeptLibraryFilesInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Application\DTO\EpisodeToFetch;
use App\SpokenAudio\Application\DTO\KeptEpisode;
use App\SpokenAudio\Application\Port\EpisodeFilesInterface;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Application\Settings\PodcastLimits;
use App\SpokenAudio\Application\Settings\SpokenAudioSettingDefinitions;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use Psr\Clock\ClockInterface;

/** Keeps the fetched files within the limit: those that nobody has heard for the longest time go first. */
final readonly class EpisodeStorage
{
    public function __construct(
        private EpisodeQueueInterface $queue,
        private EpisodeFilesInterface $files,
        private KeptLibraryFilesInterface $index,
        private PodcastRepositoryInterface $podcasts,
        private SystemSettingsPortInterface $settings,
        private TransactionPortInterface $transaction,
        private ClockInterface $clock,
    ) {}

    /**
     * Makes room for the rest of a file.
     *
     * @return ?int how many bytes the file may have, 0 when it never fits; null when nothing may go for it now
     */
    public function roomFor(EpisodeToFetch $turn): ?int
    {
        $limit = $this->settings->get(SpokenAudioSettingDefinitions::STORAGE_GIB) * 1024 ** 3;
        $expected = min(PodcastLimits::FILE_BYTES, max($turn->part['total'] ?? $turn->size ?? PodcastLimits::USUAL_BYTES, $turn->partBytes));
        if ($expected > $limit) {
            return 0;
        }
        $rest = $expected - $turn->partBytes;
        $room = $this->room($turn, $limit);
        if ($room < $rest && $room + $this->queue->bytesThatMayGo($this->clock->now()) < $rest) {
            // Nothing goes in vain.
            return null;
        }
        while ($room < $rest && ($next = $this->queue->firstToGo($this->clock->now())) !== null) {
            $this->release($next);
            $room = $this->room($turn, $limit);
        }

        // A file can be larger than its feed says.
        return $room < $rest ? null : min(PodcastLimits::FILE_BYTES, $turn->partBytes + $room);
    }

    /** The episode stays in the lists, with everybody's places in it, and can be fetched again. */
    public function release(KeptEpisode $kept): void
    {
        $path = $this->transaction->run(function () use ($kept): ?string {
            $this->podcasts->lockShow($kept->library, $kept->show);
            $path = $this->queue->release($kept->episode, $this->clock->now());
            if ($path !== null) {
                $this->index->forget($kept->library, [$path]);
            }

            return $path;
        });
        if ($path !== null) {
            $this->files->remove($kept->library, $path);
        }
    }

    /** @return bool whether the file of an episode had disappeared from the disk, so that the server holds it no more */
    public function releaseIfGone(PublicId $episode): bool
    {
        $kept = $this->queue->findKept($episode);
        if ($kept === null || $this->files->isThere($kept->path)) {
            return false;
        }
        $this->release($kept);

        return true;
    }

    /** Removes what a worker that died left behind, a day later. */
    public function tidy(): void
    {
        foreach ($this->queue->libraries() as $library) {
            $old = $this->files->old($library);
            foreach ($old === [] ? [] : $this->queue->withoutFile(array_keys($old)) as $episode) {
                $this->files->remove($library, ...$old[$episode]);
            }
        }
    }

    private function room(EpisodeToFetch $turn, int $limit): int
    {
        $free = $this->files->freeBytes($turn->library);

        return min($limit - $this->queue->bytesHeld(), $free === null ? PHP_INT_MAX : $free - PodcastLimits::FREE_BYTES);
    }
}
