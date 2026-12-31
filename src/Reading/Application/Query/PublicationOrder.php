<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

enum PublicationOrder: string
{
    case Title = 'title_asc';

    /** The titles that the member loves, then the others, both by title. */
    case Loved = 'loved_desc';
}
