<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Asks for automatic MusicBrainz matches of albums through the album match queue.
 *
 * An album is requested only when a match has something to do: it has no release yet, or it is
 * matched and holds a song no match has compared yet. Call it only after the album's songs are
 * committed.
 */
interface AlbumMatchRequestInterface
{
    /**
     * Request matches for albums an import or rescan touched, or that an album merge or a manual
     * apply left with songs no match compared, while automatic matching is on; does nothing while it
     * is off. An album left for review is requested only when its song count is no longer the one the
     * matcher checked, or when files modified since that check name a release in their tags. The
     * requests fall due after a settling delay, so that the album's other discs land first.
     */
    public function requestAfterImport(Uuid ...$albumIds): void;

    /**
     * Request an album's match for an admin, whatever the automatic matching switch says, also when
     * the album was left for review; it falls due at once.
     */
    public function requestForAdmin(Uuid $albumId): void;
}
