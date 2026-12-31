<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

use App\Shared\Domain\Model\Uuid;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Which round of a long background work is running, by the name of the work. The turns of a round queue each
 * other and carry its token. The application cache holds the token for as long as the next turn may take to
 * come, so a round whose turn was lost lapses and the next request starts another. Losing the entry early, or
 * two requests in one moment, at worst let a second round start, and the older one then ends at its next turn.
 */
final readonly class WorkRounds
{
    /** The longest turn, and the wait for a busy worker. */
    private const int HELD_SECONDS = 900;

    public function __construct(private CacheItemPoolInterface $cache)
    {
    }

    /** @return string|null the new round's token; null while another round runs */
    public function start(string $work): ?string
    {
        if ($this->isRunning($work)) {
            return null;
        }
        $round = Uuid::v7()->toString();
        $this->store($work, $round);

        // Of two requests in one moment, the one whose token was replaced leaves the work to the other.
        return $this->current($work) === $round ? $round : null;
    }

    public function isRunning(string $work): bool
    {
        return $this->current($work) !== null;
    }

    /** @return bool false when another round took this one's place */
    public function hold(string $work, string $round): bool
    {
        if (!in_array($this->current($work), [null, $round], true)) {
            return false;
        }
        $this->store($work, $round);

        return true;
    }

    public function end(string $work, string $round): void
    {
        if ($this->current($work) === $round) {
            $this->cache->deleteItem(self::key($work));
        }
    }

    private function current(string $work): ?string
    {
        $item = $this->cache->getItem(self::key($work));

        return $item->isHit() ? $item->get() : null;
    }

    private function store(string $work, string $round): void
    {
        $this->cache->save($this->cache->getItem(self::key($work))->set($round)->expiresAfter(self::HELD_SECONDS));
    }

    private static function key(string $work): string
    {
        return $work . '.round';
    }
}
