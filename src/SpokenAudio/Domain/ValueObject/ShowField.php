<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What an administrator can correct of a podcast show. A corrected field is locked: no scan changes it. */
enum ShowField: string
{
    case Title = 'title';
    case Author = 'author';
    case Description = 'description';
    case Cover = 'cover';
}
