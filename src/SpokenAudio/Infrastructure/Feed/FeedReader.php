<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Application\Port\FeedReaderInterface;
use App\SpokenAudio\Application\Port\ReadFeedInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(FeedReaderInterface::class)]
final readonly class FeedReader implements FeedReaderInterface
{
    public function __construct(private ClockInterface $clock) {}

    #[\Override]
    public function read(string $path): ReadFeedInterface
    {
        return FeedFile::open($path, $this->clock->now());
    }

    #[\Override]
    public function linkIn(string $path): ?string
    {
        return FeedLink::in($path);
    }
}
