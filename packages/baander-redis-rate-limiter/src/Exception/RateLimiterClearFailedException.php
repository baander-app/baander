<?php

declare(strict_types=1);

namespace Baander\RedisRateLimiter\Exception;

use RuntimeException;

final class RateLimiterClearFailedException extends RuntimeException
{
    /**
     * @param list<string> $failed
     * @param list<string> $cleared the limiters that the same call cleared
     */
    private function __construct(
        public readonly array $failed,
        public readonly array $cleared,
    ) {
        parent::__construct(sprintf('Failed to clear the state of rate limiter(s): %s', implode(', ', $failed)));
    }

    /**
     * @param list<string> $names
     * @param list<string> $cleared the limiters that the same call cleared
     */
    public static function forLimiters(array $names, array $cleared = []): self
    {
        return new self($names, $cleared);
    }
}
