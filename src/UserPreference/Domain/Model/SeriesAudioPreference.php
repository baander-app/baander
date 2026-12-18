<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

final readonly class SeriesAudioPreference
{
    public function __construct(public int $version, public ?AudioChoice $choice)
    {
    }
}
