<?php

declare(strict_types=1);

namespace App\Transcode\Application\CommandHandler;

use App\Transcode\Application\Command\ExpireStaleTranscodeSessionsCommand;
use App\Transcode\Application\Service\StaleTranscodeSessionExpiry;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Ends the sessions of clients that have left and removes no job: the hourly job cleanup removes
 * what those sessions held. It runs every minute, so the worker of a tab that closed or crashed
 * stops within minutes rather than at the next cleanup.
 */
#[AsMessageHandler]
final readonly class ExpireStaleTranscodeSessionsHandler
{
    public function __construct(private StaleTranscodeSessionExpiry $staleSessions) {}

    /** @return int The number of sessions that expired */
    public function __invoke(ExpireStaleTranscodeSessionsCommand $command): int
    {
        return $this->staleSessions->expire();
    }
}
