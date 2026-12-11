<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A resident process's bootstrap peaks above the working set of the loop that follows it, and
 * the Zend allocator keeps the chunks freed since then cached for reuse. Releasing them once,
 * between the bootstrap and the loop, hands that memory back to the system for as long as the
 * loop stays below the bootstrap's peak.
 */
#[Exclude]
final class BootstrapMemory
{
    public static function release(): void
    {
        // Cyclic garbage the bootstrap left behind holds chunks the cache release cannot reach.
        gc_collect_cycles();
        gc_mem_caches();
    }
}
