<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\SpokenAudio\Application\DTO\FetchedFeed;
use App\SpokenAudio\Application\Exception\FeedRefusedException;
use App\SpokenAudio\Application\Service\CoverPicture;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;

/** The publishers' servers, which are asked over HTTPS at public addresses alone. */
interface FeedSourceInterface
{
    /**
     * The feed at an address that a member typed, or the one that the web page at it names.
     *
     * @throws FeedRefusedException
     */
    public function find(FeedAddress $typed): FetchedFeed;

    /**
     * Reads a feed again.
     *
     * @return ?FetchedFeed null when it has not changed since the last reading
     *
     * @throws FeedRefusedException
     */
    public function readAgain(PodcastFeed $feed): ?FetchedFeed;

    /** @return ?CoverPicture null for anything but a picture, also when nothing answers */
    public function picture(#[\SensitiveParameter] string $address): ?CoverPicture;
}
