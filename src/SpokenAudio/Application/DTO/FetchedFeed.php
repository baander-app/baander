<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\SpokenAudio\Application\Port\ReadFeedInterface;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;

/** A feed as its publisher sent it. Its file goes with this object. */
final readonly class FetchedFeed
{
    /**
     * @param FeedAddress   $address   where the feed is for good, which can be another address than the asked one
     * @param list<string>  $addresses all on the way to it
     * @param \Closure(): void $discard removes the file
     */
    public function __construct(
        public ReadFeedInterface $read,
        public FeedAddress $address,
        #[\SensitiveParameter]
        public array $addresses,
        public ?string $etag,
        public ?string $modified,
        private \Closure $discard,
    ) {}

    public function __destruct()
    {
        ($this->discard)();
    }
}
