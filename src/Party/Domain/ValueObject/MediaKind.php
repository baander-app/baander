<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/** The kind of media a queued item refers to; it stays known after the media itself is deleted. */
enum MediaKind: string
{
    case Video = 'video';
    case Song = 'song';
}
