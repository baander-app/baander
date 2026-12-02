<?php

declare(strict_types=1);

namespace App\Transcode\Application\Service;

use App\Session\Application\Port\PlaybackClientPresenceInterface;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Domain\Model\TranscodeSession;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Ends transcode sessions whose client can no longer be playing them.
 *
 * A client that leaves without cancelling keeps its session, and the session
 * keeps its job: the worker holds the execution at the lead throttle and renews
 * its lease for as long as the session exists. Expiry cancels the execution so
 * the worker lets go, ends the session and releases the job, which job cleanup
 * can then remove with its output.
 *
 * A client has left when its session has been untouched for IDLE_SECONDS, or when
 * the playback destination its job's request identity names has had no available
 * registration for ABSENT_CLIENT_SECONDS. A web player's tab registers that
 * destination; a client that registers none, such as one holding a signed URL,
 * is judged by the idle rule alone.
 */
final readonly class StaleTranscodeSessionExpiry
{
    /**
     * The longest lifetime of a signed stream URL. Every playback report and
     * every signing touches the session, so a session untouched for this long
     * has no client holding a URL that still plays. A paused player sends no
     * reports but renews its URL before it ends, and so never expires.
     */
    public const int IDLE_SECONDS = 86400;

    /**
     * A page renews its registration every 10 seconds, and the registration
     * lapses 30 seconds after the last renewal. A hidden page whose timers the
     * browser throttles to one a minute goes unregistered for up to 30 seconds
     * of each minute, and a page that reloads registers again within seconds.
     * A minute without any registration outlasts both.
     */
    public const int ABSENT_CLIENT_SECONDS = 60;

    public function __construct(
        private TranscodeSessionPortInterface $sessionPort,
        private TranscodeSessionControl $control,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private TranscodeJobPortInterface $jobs,
        private PlaybackClientPresenceInterface $clients,
    ) {}

    /** @return int The number of sessions that expired */
    public function expire(): int
    {
        $cutoff = $this->clock->now()->modify(sprintf('-%d seconds', self::IDLE_SECONDS));
        $expired = 0;
        foreach ($this->sessionPort->findActive() as $candidate) {
            try {
                if ($candidate->getUpdatedAt() > $cutoff && !$this->clientGone($candidate)) {
                    continue;
                }
                // A client that reported, signed or registered since the read keeps its session. A
                // finished presentation keeps its own: it costs no worker and is not orphaned output,
                // and the same client resumes it without a new encode.
                $stays = fn (TranscodeSession $current, bool $finished): bool => $finished
                    || ($current->getUpdatedAt() > $cutoff && !$this->clientGone($current));
                if ($this->control->end($candidate, $stays)) {
                    ++$expired;
                }
            } catch (Throwable $failure) {
                // One session that cannot expire must not keep the others, or the
                // job cleanup that follows, from running; the next run tries it again.
                $this->logger->error('A stale transcode session could not be expired.', [
                    'session' => $candidate->getId()->toString(),
                    'exception' => $failure,
                ]);
            }
        }

        return $expired;
    }

    private function clientGone(TranscodeSession $session): bool
    {
        $job = $this->jobs->findByUuid($session->getJobId());

        return $job !== null && $this->clients->isGone($session->getUserId(), $job->getRequestId(), self::ABSENT_CLIENT_SECONDS);
    }
}
