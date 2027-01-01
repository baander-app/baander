<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What says when an episode came out, the best source first after a correction. */
enum DateSource: string
{
    case Corrected = 'corrected';
    case Feed = 'feed';
    case Tag = 'tag';
    case Sidecar = 'sidecar';
    case Name = 'name';
    /** A tag that states the year alone. */
    case Year = 'year';
    /** The time at which the feed listed the episode first, when it states none that can be. */
    case Seen = 'seen';
    /** The time at which the file was written, which a copy or a tag program changes. */
    case File = 'file';
}
