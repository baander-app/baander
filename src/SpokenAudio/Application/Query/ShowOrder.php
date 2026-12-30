<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

enum ShowOrder: string
{
    case Title = 'title_asc';
    case TitleDescending = 'title_desc';
    /** The show with the newest episode first. */
    case Latest = 'latest_desc';
}
