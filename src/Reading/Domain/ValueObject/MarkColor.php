<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

enum MarkColor: string
{
    case Yellow = 'yellow';
    case Green = 'green';
    case Blue = 'blue';
    case Pink = 'pink';
}
