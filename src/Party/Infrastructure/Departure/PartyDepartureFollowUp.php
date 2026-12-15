<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Departure;

use App\Shared\Application\Port\AccountDepartureFollowUpInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\PartyPlaybackEndPortInterface;
use Psr\Log\LoggerInterface;

/**
 * Ends a disabled member's party transcode playbacks once the disable has committed. The leave
 * turn of PartyAccountDeparture runs inside Auth's transaction and dispatches no party event, so
 * PartyPlaybackEndListener never hears of it; without this, the playbacks would encode until they
 * idle out. A failure is logged: the grant check still refuses each fetch of the playback.
 *
 * In Infrastructure because only Party Infrastructure may reach Transcode's party playback contract.
 */
final readonly class PartyDepartureFollowUp implements AccountDepartureFollowUpInterface
{
    public function __construct(
        private PartyPlaybackEndPortInterface $playbacks,
        private LoggerInterface $logger,
    ) {
    }

    public function departed(Uuid $userId): void
    {
        try {
            $this->playbacks->endUngrantedOf($userId);
        } catch (\Throwable $failure) {
            $this->logger->warning('Ending the party playbacks of a disabled account failed.', ['user' => $userId->toString(), 'exception' => $failure]);
        }
    }
}
