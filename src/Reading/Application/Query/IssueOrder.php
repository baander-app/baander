<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

enum IssueOrder: string
{
    case Newest = 'date_desc';

    /** The other one from its end, so that the issue after another in the list is also the next one of the reader. */
    case Oldest = 'date_asc';
}
