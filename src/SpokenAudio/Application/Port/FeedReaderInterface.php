<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\SpokenAudio\Application\Exception\NoPodcastException;

/** Understands the files that come from the addresses of podcasts. */
interface FeedReaderInterface
{
    /**
     * @param string $path of a file that is the caller's own, which can be mended
     *
     * @throws NoPodcastException for anything but the feed of a podcast
     */
    public function read(string $path): ReadFeedInterface;

    /** @return ?string the address of the feed that a web page names, which can be relative to that of the page */
    public function linkIn(string $path): ?string;
}
