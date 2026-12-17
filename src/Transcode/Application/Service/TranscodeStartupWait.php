<?php

declare(strict_types=1);

namespace App\Transcode\Application\Service;

use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\PreparationStage;

/**
 * Waits, after the admission transactions have committed, until a media worker has accepted each
 * session of one start. The sessions share one bound, the admission deadline: a worker launches a
 * child for every pending admission it has a slot for, so a start of several tiers waits as long as
 * its slowest tier rather than the sum of them.
 */
final readonly class TranscodeStartupWait
{
    private const int STARTUP_POLLS = 50;

    public function __construct(
        private TranscodeExecutionOwnershipPort $ownership,
        private SleeperInterface $sleeper,
        private TranscodeSessionShare $share,
    ) {}

    /**
     * A start that fails leaves no admission pending: those still waiting are refused, and the
     * sessions a worker already accepted stay with the client, whose next start hands them back.
     * A start that no worker accepted in time names the slot wait when every video slot is
     * occupied; its own admissions are refused first, and the work of the sessions no worker
     * accepted does not count toward the slots.
     *
     * @param list<TranscodeSession> $sessions
     * @throws TranscodeStartupUnavailableException when a worker refused a session, or none accepted it in time
     */
    public function await(array $sessions, string $requestId): void
    {
        $waiting = $sessions;
        for ($poll = 0; $poll < self::STARTUP_POLLS && $waiting !== []; $poll++) {
            foreach ($waiting as $index => $session) {
                $runtime = $this->ownership->find($session->getJobId());
                if (self::accepted($runtime, $session)) {
                    unset($waiting[$index]);
                } elseif (self::ended($runtime, $session)) {
                    $this->refuse(array_diff_key($waiting, [$index => true]), $requestId);
                    throw new TranscodeStartupUnavailableException();
                }
            }
            if ($waiting !== []) {
                $this->sleeper->sleep(0.1);
            }
        }
        $unaccepted = $this->refuse($waiting, $requestId);
        if ($unaccepted !== []) {
            throw new TranscodeStartupUnavailableException(
                $this->share->everyVideoSlotOccupied(self::ids($unaccepted)) ? PreparationStage::AwaitingVideoSlot : null,
            );
        }
    }

    /**
     * Refuses each admission still pending. One a worker accepted while the deadline passed is not
     * refused and counts as accepted.
     *
     * @param array<int, TranscodeSession> $sessions
     * @return array<int, TranscodeSession> the sessions no worker accepted
     */
    private function refuse(array $sessions, string $requestId): array
    {
        return array_filter(
            $sessions,
            fn (TranscodeSession $session): bool => $this->ownership->expireAdmission($session->getJobId(), $session->getId(), $requestId)
                || !self::accepted($this->ownership->find($session->getJobId()), $session),
        );
    }

    /**
     * @param array<int, TranscodeSession> $sessions
     * @return list<Uuid>
     */
    private static function ids(array $sessions): array
    {
        return array_map(static fn (TranscodeSession $session): Uuid => $session->getId(), $sessions) |> array_values(...);
    }

    private static function accepted(?TranscodeRuntimeSnapshot $runtime, TranscodeSession $session): bool
    {
        return $runtime !== null && $runtime->sessionId->equals($session->getId())
            && ($runtime->outcome === 'complete' || ($runtime->ownershipLive && in_array($runtime->outcome, ['accepted', 'ready'], true)));
    }

    private static function ended(?TranscodeRuntimeSnapshot $runtime, TranscodeSession $session): bool
    {
        return $runtime !== null && $runtime->sessionId->equals($session->getId())
            && in_array($runtime->outcome, ['refused', 'failed', 'cancelled'], true);
    }
}
