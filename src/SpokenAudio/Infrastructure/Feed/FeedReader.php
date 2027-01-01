<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

use App\Shared\Application\Port\SleeperInterface;
use App\SpokenAudio\Application\Port\FeedReaderInterface;
use App\SpokenAudio\Application\Port\ReadFeedInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(FeedReaderInterface::class)]
final readonly class FeedReader implements FeedReaderInterface
{
    /** Reading blocks the web worker in which a member subscribes; it answers others meanwhile. */
    private const float PAUSE_SECONDS = 0.001;

    public function __construct(
        private ClockInterface $clock,
        private SleeperInterface $sleeper,
    ) {}

    #[\Override]
    public function read(string $path): ReadFeedInterface
    {
        return FeedFile::open($path, $this->clock->now(), fn () => $this->sleeper->sleep(self::PAUSE_SECONDS));
    }

    #[\Override]
    public function linkIn(string $path): ?string
    {
        return FeedLink::in($path);
    }
}
