<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\KeptLibraryFilesInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\SpokenAudio\Application\DTO\EpisodeToFetch;
use App\SpokenAudio\Application\DTO\ReadAudioFile;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\Port\EpisodeFilesInterface;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\Service\EpisodeDescriber;
use LogicException;
use Psr\Clock\ClockInterface;

/** Files the complete file of an episode, read as an import reads files. */
final readonly class EpisodeArrival
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private EpisodeQueueInterface $queue,
        private EpisodeFilesInterface $files,
        private KeptLibraryFilesInterface $index,
        private AudioFileReaderInterface $reader,
        private PodcastCovers $covers,
        private TransactionPortInterface $transaction,
        private ClockInterface $clock,
    ) {}

    /** @return bool false when it is no audio that the server plays */
    public function file(EpisodeToFetch $turn): bool
    {
        // A worker that ended before the transaction left the file with its name.
        $file = $this->files->find($turn->library, $turn->publicId);
        $read = $this->reader->read($file->absolutePath ?? $this->files->partOf($turn->library, $turn->publicId));
        if (!$read->contents->isReadable() || $read->container === null) {
            $this->files->dropPart($turn->library, $turn->publicId);
            $this->files->remove($turn->library, ...($file === null ? [] : [$file->absolutePath]));

            return false;
        }
        $file ??= $this->files->keep($turn->library, $turn->publicId, $read->container);
        $isFiled = $this->transaction->run(function () use ($turn, $file, $read): bool {
            $this->podcasts->lockLibrary($turn->library);
            if (!$this->queue->keep($turn, $this->clock->now())) {
                return false;
            }
            $this->index->record($turn->library, $file);
            $this->describe($turn, $file, $read);

            return true;
        });
        if ($isFiled) {
            $this->covers->refreshEpisodesOf($turn->library, $turn->show);
        } else {
            $this->files->remove($turn->library, $file->absolutePath);
        }

        return true;
    }

    /** What the feed says stays, and the file gives what the feed leaves out. */
    private function describe(EpisodeToFetch $turn, DiscoveredFile $file, ReadAudioFile $read): void
    {
        $episode = $this->podcasts->findEpisode($turn->episode) ?? throw new LogicException('An enclosure has an episode.');
        $episode->relocate($file->absolutePath, $file->relativePath);
        $episode->replaceContents($file->hash, $file->size, $read->contents);
        $episode->describe($episode->getFacts()->completedFrom(EpisodeDescriber::ofTags($read->contents->tags)), $episode->getState()->described);
        $episode->carryPictures($read->coverHash, null);
        $this->podcasts->saveEpisode($episode);
        if ($read->chapters != $this->podcasts->findChapters($episode->getId())) {
            $this->podcasts->replaceChapters($episode, $read->chapters);
        }
    }
}
