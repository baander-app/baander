<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

/** The video disc standard whose navigation structure a backup holds. */
enum DiscFormat: string
{
    case Dvd = 'dvd';
    case Bluray = 'bluray';
}
