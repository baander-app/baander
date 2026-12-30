<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;

final readonly class EpisodeDetail
{
    /**
     * @param string             $path      below the library's folder
     * @param int                $size      in bytes
     * @param bool               $available whether the last scan found the file
     * @param list<EpisodeField> $corrected the fields that no import changes any more
     */
    public function __construct(
        public EpisodeSummary $summary,
        public string $path,
        public int $size,
        public AudioCondition $condition,
        public bool $available,
        public array $corrected,
    ) {}
}
