<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\PurgeEndedPartiesCommand;
use App\Party\Application\Service\PartyRecaps;
use App\Party\Domain\Repository\SyncedPartySessionRepositoryInterface;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes ended parties once their recap is no longer readable, oldest first, a batch per
 * statement: each batch commits on its own and holds its rows' locks only while it runs. A
 * cancellation takes effect before the next batch.
 */
final readonly class PurgeEndedPartiesHandler
{
    public const int BATCH = 100;

    public function __construct(
        private SyncedPartySessionRepositoryInterface $sessions,
        private JobCancellationCheckpointInterface $checkpoint,
    ) {
    }

    /**
     * @return string the run's outcome, which the scheduler records and the console prints
     *
     * @throws JobCancelledException when an operator cancelled the run
     */
    #[AsMessageHandler]
    public function __invoke(PurgeEndedPartiesCommand $command): string
    {
        $deleted = 0;
        do {
            $this->checkpoint->check();
            $batch = $this->sessions->purgeEnded(PartyRecaps::DAYS, self::BATCH);
            $deleted += $batch;
        } while ($batch === self::BATCH);

        return sprintf('Deleted %d %s that ended %d or more days ago.', $deleted, $deleted === 1 ? 'party' : 'parties', PartyRecaps::DAYS);
    }
}
