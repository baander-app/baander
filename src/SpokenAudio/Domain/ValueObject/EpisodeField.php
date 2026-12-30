<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What an administrator can correct of an episode. A corrected field is locked: no scan changes it. */
enum EpisodeField: string
{
    case Title = 'title';
    case Date = 'date';
    case Season = 'season';
    case Number = 'number';
    case Description = 'description';
}
