<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

final readonly class SeriesSubtitlePreference
{
    public function __construct(public int $version, public ?SubtitleChoice $choice)
    {
    }
}
