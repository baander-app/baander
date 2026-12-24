<?php

declare(strict_types=1);

namespace App\Lyrics\Application\Port;

use App\Lyrics\Domain\Model\Lyrics;
use App\Shared\Domain\Model\Uuid;

/**
 * Reads the lyrics of a song.
 *
 * Fetching from LRCLIB, searching it and applying a search result are the
 * FetchLyricsCommand, SearchLyricsQuery and ApplyLyricsCommand use cases.
 */
interface LyricsPortInterface
{
    /**
     * The song's own lyrics, or else those stored for it from a provider. Reads the database only
     * and never asks a provider.
     */
    public function findBySongId(Uuid $songId): ?Lyrics;
}
