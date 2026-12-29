<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

enum IssueDatePrecision: string
{
    case Day = 'day';
    case Month = 'month';
}
