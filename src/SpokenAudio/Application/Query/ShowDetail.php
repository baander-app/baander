<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\ShowField;

final readonly class ShowDetail
{
    /**
     * @param ?string         $folder    below the library's folder; null while another show has it, and for one that comes from a feed
     * @param ?Subscription   $feed      null for a show from a folder
     * @param list<ShowField> $corrected the fields that no import changes any more
     */
    public function __construct(
        public ShowSummary $summary,
        public ?string $folder,
        public array $corrected,
        public ?Subscription $feed = null,
    ) {}
}
