<?php

declare(strict_types=1);

namespace App\Library\Application\DTO;

enum DiscCandidateKind: string
{
    case DvdFolder = 'dvd_folder';
    case BlurayFolder = 'bluray_folder';
    case IsoImage = 'iso_image';
}
