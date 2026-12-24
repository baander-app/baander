<?php

declare(strict_types=1);

namespace App\Lyrics\Infrastructure\Service;

use App\Catalog\Application\Port\SongLookupInterface;
use App\Lyrics\Application\Port\LyricsPortInterface;
use App\Lyrics\Domain\Model\Lyrics;
use App\Lyrics\Domain\Repository\LyricsRepositoryInterface;
use App\Lyrics\Domain\ValueObject\LyricsText;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;

/** Reads a song's own lyrics from Catalog, and those of a provider from the lyrics table. */
final class LyricsService implements LyricsPortInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly LyricsRepositoryInterface $lyricsRepository,
        private readonly SongLookupInterface $songs,
    ) {
    }

    public function findBySongId(Uuid $songId): ?Lyrics
    {
        $this->logger->debug('Fetching lyrics by song ID', [
            'song_id' => $songId->toString(),
        ]);

        $own = LyricsText::parse($this->songs->findLyrics($songId) ?? '');

        return $own !== null ? Lyrics::ofSong($songId, $own) : $this->lyricsRepository->findBySongId($songId);
    }
}
