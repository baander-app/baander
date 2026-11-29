<?php

declare(strict_types=1);

namespace App\UserPreference\Application\DTO;

final readonly class SubtitleSelectionView
{
    /** @param array{mode:string,language:?string,forced:?bool,sdh:?bool,title:?string}|null $choice */
    public function __construct(public int $version, public ?array $choice, public ?string $effectiveTrackKey, public string $source)
    {
    }
}
