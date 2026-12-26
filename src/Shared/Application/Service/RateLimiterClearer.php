<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

use App\Shared\Application\Actor;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Baander\RedisRateLimiter\Administration\RateLimiterAdministrationInterface;
use Baander\RedisRateLimiter\Exception\RateLimiterClearFailedException;
use Baander\RedisRateLimiter\Exception\UnknownRateLimiterException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Clears rate limiter state, and logs and records who cleared which limiters. The admin monitor
 * routes, which admit only super admins, and `app:rate-limiter:clear` both go through here.
 *
 * The state is in Redis, so the record cannot share a transaction with it. A clear whose record
 * fails stays cleared, and the error log then names the administrator and the limiters.
 */
final readonly class RateLimiterClearer
{
    public function __construct(
        private RateLimiterAdministrationInterface $rateLimiters,
        private AdministratorActionsInterface $actions,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $actor the signed-in super admin's user ID, or {@see Actor::CLI}
     *
     * @throws UnknownRateLimiterException
     * @throws RateLimiterClearFailedException
     */
    public function clear(string $actor, string $name): void
    {
        $this->rateLimiters->clear($name);
        $this->logCleared($actor, [$name]);
    }

    /**
     * @param string $actor the signed-in super admin's user ID, or {@see Actor::CLI}
     *
     * @return list<string> names of the cleared limiters
     *
     * @throws RateLimiterClearFailedException when any limiter could not be cleared; the others stay cleared
     */
    public function clearAll(string $actor): array
    {
        try {
            $cleared = $this->rateLimiters->clearAll();
        } catch (RateLimiterClearFailedException $exception) {
            $this->logger->warning('Clearing every rate limiter left some limiters uncleared.', [
                'actor' => $actor,
                'error' => $exception->getMessage(),
            ]);
            if ($exception->cleared !== []) {
                $this->record($actor, $exception->cleared, $exception->failed);
            }

            throw $exception;
        }

        $this->logCleared($actor, $cleared);

        return $cleared;
    }

    /** @param list<string> $limiters */
    private function logCleared(string $actor, array $limiters): void
    {
        $this->logger->notice('Rate limiter state cleared.', [
            'actor' => $actor,
            'limiters' => $limiters,
        ]);
        $this->record($actor, $limiters);
    }

    /**
     * @param list<string> $limiters
     * @param list<string> $failed
     */
    private function record(string $actor, array $limiters, array $failed = []): void
    {
        try {
            $this->transaction->run(fn () => $this->actions->record(
                AdministratorAction::RateLimitersCleared,
                $actor,
                details: ['limiters' => $limiters, 'failed' => $failed],
            ));
        } catch (Throwable $exception) {
            $this->logger->error('Rate limiter state was cleared, but the record of it could not be stored.', [
                'actor' => $actor,
                'limiters' => $limiters,
                'exception' => $exception,
            ]);
        }
    }
}
