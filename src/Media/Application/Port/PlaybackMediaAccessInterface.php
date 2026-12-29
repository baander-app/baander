<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Whether an owner may play a track, a video or a spoken item: through their own libraries, or, when the request
 * names a party, through that party's playback grant once their own libraries refuse it. A request
 * that names no party is decided by the owner's libraries alone.
 */
interface PlaybackMediaAccessInterface
{
    /** @throws PlaybackMediaUnavailable when current scoped visibility is denied and no named party grants the track. */
    public function assertTrackAccess(Uuid $owner, PublicId $track, ?PublicId $party = null): void;

    /**
     * The same for every track of a queue, by the owner's libraries alone and in as few statements as they fit.
     *
     * @param list<PublicId> $tracks
     *
     * @throws PlaybackMediaUnavailable when one of them is missing or denied
     */
    public function assertTracksAccess(Uuid $owner, array $tracks): void;

    /** @throws PlaybackMediaUnavailable when current scoped visibility is denied and no named party grants the video. */
    public function assertVideoAccess(Uuid $owner, PublicId $video, ?PublicId $party = null): void;

    /**
     * No party plays a book or an episode, so the owner's libraries alone decide.
     *
     * @throws PlaybackMediaUnavailable when there is no such item, or current scoped visibility is denied
     */
    public function assertSpokenAccess(Uuid $owner, PublicId $item): void;

    /**
     * The libraries the owner reads the video's own playback data in, such as its source, tracks and
     * subtitles: their own when those show the video, else, through the named party's grant, only
     * the libraries that hold the video.
     *
     * @throws PlaybackMediaUnavailable when neither admits the video
     */
    public function videoScope(Uuid $owner, PublicId $video, ?PublicId $party = null): LibraryReadScope;
}
