<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What says when an episode came out, the best source first after a correction. */
enum DateSource: string
{
    case Corrected = 'corrected';
    case Tag = 'tag';
    case Sidecar = 'sidecar';
    case Name = 'name';
    /** A tag that states the year alone. */
    case Year = 'year';
    /** The time at which the file was written, which a copy or a tag program changes. */
    case File = 'file';

    public function statesTheDay(): bool
    {
        return $this !== self::Year && $this !== self::File;
    }
}
