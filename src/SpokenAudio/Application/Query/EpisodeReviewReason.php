<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

enum EpisodeReviewReason: string
{
    case Damaged = 'damaged';
    case Unsupported = 'unsupported';
    /** The date is only known from the time of the file. */
    case UncertainDate = 'uncertain_date';
}
