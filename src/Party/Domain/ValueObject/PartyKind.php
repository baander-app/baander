<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/** What a party plays, fixed when it starts: a watch party plays videos, a jam plays songs. */
enum PartyKind: string
{
    case WatchParty = 'watch_party';
    case Jam = 'jam';

    public function plays(MediaKind $media): bool
    {
        return $this->media() === $media;
    }

    public function media(): MediaKind
    {
        return match ($this) {
            self::WatchParty => MediaKind::Video,
            self::Jam => MediaKind::Song,
        };
    }
}
