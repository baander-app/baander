<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;

/** How a member hears a show. */
final readonly class ShowChoice
{
    /**
     * @param ?ListeningSpeed $speed  null while the member's default speed holds
     * @param bool            $notify whether the member is told about new episodes
     */
    public function __construct(
        public bool $oldestFirst = false,
        public ?ListeningSpeed $speed = null,
        public bool $notify = false,
    ) {}
}
