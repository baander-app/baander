<?php

declare(strict_types=1);

namespace App\Reading\Application\Message;

/** Finds the language of one title in the words of its pages and queues the next turn of the round while titles wait. */
final readonly class FindLanguagesMessage
{
    /** @param string|null $round the round this turn belongs to; null starts one, unless one is running */
    public function __construct(public ?string $round = null)
    {
    }
}
