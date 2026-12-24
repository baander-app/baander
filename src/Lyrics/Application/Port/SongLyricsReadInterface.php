<?php

declare(strict_types=1);

namespace App\Lyrics\Application\Port;

use App\Lyrics\Application\DTO\SongLyrics;
use App\Shared\Domain\Model\Uuid;

/** Reads a song's lyrics for other contexts. */
interface SongLyricsReadInterface
{
    /**
     * The song's own lyrics, or else those stored for it from a provider; null when it has none or
     * is instrumental. The caller has checked that the member may read the song.
     */
    public function lyricsOf(Uuid $songId): ?SongLyrics;
}
