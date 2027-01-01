<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What a feed says of its show. */
final readonly class FeedFacts
{
    /**
     * @param ShowFacts    $show      with a title, and without the address of the feed
     * @param ?string      $picture   its address
     * @param ?string      $movedTo   the address that the publisher asks programs to read from now on
     * @param list<string> $addresses those that the feed names for itself, which can hold the key of a subscriber
     */
    public function __construct(
        public ShowFacts $show,
        #[\SensitiveParameter]
        public ?string $picture = null,
        #[\SensitiveParameter]
        public ?string $movedTo = null,
        #[\SensitiveParameter]
        public array $addresses = [],
    ) {}
}
