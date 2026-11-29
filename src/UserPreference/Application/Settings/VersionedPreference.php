<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Settings;

enum VersionedPreference: string
{
    case Audio = 'audio';
    case Player = 'player';
    case Layout = 'layout';

    public function key(): string
    {
        return 'preferences.' . $this->value;
    }
}
