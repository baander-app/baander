<?php

declare(strict_types=1);

namespace App\UserPreference\Application\DTO;

final readonly class AudioSelectionView
{
    /** @param array{language:string,channels:int,commentary:bool}|null $choice */
    public function __construct(public int $version, public ?array $choice, public ?string $effectiveTrackKey, public string $source)
    {
    }
}
