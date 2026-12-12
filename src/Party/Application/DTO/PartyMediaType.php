<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\MediaKind;

/** What a member names to start a party from or add to its queue. */
enum PartyMediaType: string
{
    case Video = 'video';
    case Episode = 'episode';
    case Song = 'song';
    case Album = 'album';

    /** The kind of media the reference queues: an album queues songs, an episode its video. */
    public function mediaKind(): MediaKind
    {
        return match ($this) {
            self::Video, self::Episode => MediaKind::Video,
            self::Song, self::Album => MediaKind::Song,
        };
    }
}
