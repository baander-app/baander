<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Service;

use App\Shared\Domain\Model\Uuid;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Which round of measurements is running. The turns of a round queue each other and carry its token.
 * The application cache holds the token for as long as the next turn may take to come, so a round
 * whose turn was lost lapses and the next request starts another. Losing the entry early at worst
 * lets a second round start, and the older one then ends at its next turn.
 */
final readonly class SoundMeasuringRound
{
    private const string KEY = 'recommendation.sound_measuring.round';

    /** A turn's time, the last song's, and the wait for a busy worker. */
    private const int HELD_SECONDS = 900;

    public function __construct(private CacheItemPoolInterface $cache)
    {
    }

    /** @return string|null the new round's token; null while another round runs */
    public function start(): ?string
    {
        if ($this->cache->getItem(self::KEY)->isHit()) {
            return null;
        }
        $round = Uuid::v7()->toString();
        $this->store($round);

        return $round;
    }

    /** @return bool false when another round took this one's place */
    public function hold(string $round): bool
    {
        $current = $this->cache->getItem(self::KEY);
        if ($current->isHit() && $current->get() !== $round) {
            return false;
        }
        $this->store($round);

        return true;
    }

    public function end(string $round): void
    {
        $current = $this->cache->getItem(self::KEY);
        if ($current->isHit() && $current->get() === $round) {
            $this->cache->deleteItem(self::KEY);
        }
    }

    private function store(string $round): void
    {
        $this->cache->save($this->cache->getItem(self::KEY)->set($round)->expiresAfter(self::HELD_SECONDS));
    }
}
