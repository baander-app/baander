<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;

/** A podcast of a list with what its address is. One that the server does not ask is known by the digest of its text. */
final readonly class BroughtPodcast
{
    private function __construct(
        public string $name,
        public FeedAddress|FeedRefusal $address,
        public string $digest,
    ) {}

    public static function of(ListedPodcast $listed): self
    {
        $address = FeedAddress::fromText($listed->address);

        return new self($listed->name, $address, $address instanceof FeedAddress ? $address->digest() : hash('sha256', $listed->address));
    }
}
