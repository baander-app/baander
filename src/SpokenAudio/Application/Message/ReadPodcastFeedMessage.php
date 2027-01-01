<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Message;

/** Reads the feed of a show, unless another reading has made it wait again. */
final readonly class ReadPodcastFeedMessage
{
    /** @param string $show the ID of the show */
    public function __construct(public string $show) {}
}
