<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

enum MemberPlaysOrder
{
    case MostPlayed;
    case LastPlayed;
}
