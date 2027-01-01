<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Message;

/** A turn of fetching the files of episodes that were asked for. */
final readonly class FetchEpisodesMessage
{
    /** @param ?string $round the token of the round that this turn belongs to; null begins one unless one runs */
    public function __construct(public ?string $round = null) {}
}
