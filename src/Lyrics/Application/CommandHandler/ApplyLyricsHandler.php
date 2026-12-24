<?php

declare(strict_types=1);

namespace App\Lyrics\Application\CommandHandler;

use App\Lyrics\Application\Command\ApplyLyricsCommand;
use App\Lyrics\Application\DTO\LrclibRejected;
use App\Lyrics\Application\DTO\LrclibUnavailable;
use App\Lyrics\Application\Exception\LyricsProviderUnavailableException;
use App\Lyrics\Application\Exception\LyricsRequestRejectedException;
use App\Lyrics\Application\Exception\SongHasLyricsException;
use App\Lyrics\Application\Port\LrclibClientInterface;
use App\Lyrics\Application\Port\LyricsPortInterface;
use App\Lyrics\Domain\Model\Lyrics;
use App\Lyrics\Domain\Repository\LyricsRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handles ApplyLyricsCommand: fetches the LRCLIB record by ID and stores it as the song's lyrics.
 */
#[AsMessageHandler]
final readonly class ApplyLyricsHandler
{
    public function __construct(
        private LrclibClientInterface $lrclibClient,
        private LyricsPortInterface $songLyrics,
        private LyricsRepositoryInterface $lyricsRepository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SongHasLyricsException             when the song already has lyrics, which stay unchanged
     * @throws NotFoundException                  when LRCLIB has no record with the ID
     * @throws LyricsRequestRejectedException     when LRCLIB rejected the request
     * @throws LyricsProviderUnavailableException when LRCLIB did not answer
     */
    public function __invoke(ApplyLyricsCommand $command): Lyrics
    {
        $songId = $command->songId;
        if ($this->songLyrics->findBySongId($songId) !== null) {
            throw new SongHasLyricsException();
        }

        $result = $this->lrclibClient->getById($command->lrclibResultId);
        if ($result instanceof LrclibUnavailable) {
            throw new LyricsProviderUnavailableException();
        }
        if ($result instanceof LrclibRejected) {
            throw new LyricsRequestRejectedException();
        }
        if ($result === null) {
            throw new NotFoundException(sprintf('LRCLIB has no lyrics with ID %d.', $command->lrclibResultId));
        }

        // A fetch may have stored lyrics for the song since the check above.
        $lyrics = $result->toLyrics($songId);
        if (!$this->lyricsRepository->add($lyrics)) {
            throw new SongHasLyricsException();
        }

        $this->logger->info('Applied LRCLIB search result to song', [
            'song_id' => $songId->toString(),
            'lrclib_id' => $result->id,
        ]);

        return $lyrics;
    }
}
