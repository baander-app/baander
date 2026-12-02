<?php

declare(strict_types=1);

namespace App\Transcode\Application\Service;

use App\Session\Application\Port\PlaybackClientPresenceInterface;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Domain\Model\TranscodeSession;
use DateTimeImmutable;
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
 *
 * The idle rule ends every session, so no session stays active for longer than
 * IDLE_SECONDS after its last sign of life. The absence rule spares a session whose
 * presentation has finished: it holds no worker, and its client may come back to it
 * without a new encode while its stream URL still plays. Ending a finished session
 * releases its completed job, whose output the cache sweep removes by its age.
 *
 * The executions, request identities and destinations of the recently touched
 * sessions are read in a fixed number of statements; each session that may end is
 * then judged again under its own locks.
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
        foreach ($this->candidates($this->sessionPort->findActive(), $cutoff) as $candidate) {
            try {
                // A client that reported, signed or registered since the read keeps its session, and
                // a finished presentation touched since the cutoff keeps its own whether its tab is there.
                $stays = fn (TranscodeSession $current, bool $finished): bool => $current->getUpdatedAt() > $cutoff
                    && ($finished || $this->gone([$current]) === []);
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

    /**
     * The sessions that may have to end, in listing order: those untouched since the cutoff, and
     * those touched since whose execution has not finished and whose client has gone. When the reads
     * fail, the idle rule alone picks them.
     *
     * @param list<TranscodeSession> $sessions
     *
     * @return list<TranscodeSession>
     */
    private function candidates(array $sessions, DateTimeImmutable $cutoff): array
    {
        $idle = static fn (TranscodeSession $session): bool => $session->getUpdatedAt() <= $cutoff;
        $recent = array_values(array_filter($sessions, static fn (TranscodeSession $session): bool => !$idle($session)));
        try {
            $finished = $this->control->finished($recent);
            $gone = array_filter($recent, static fn (TranscodeSession $session): bool => !isset($finished[$session->getId()->toString()]))
                |> array_values(...)
                |> $this->gone(...);
        } catch (Throwable $failure) {
            $this->logger->error('The clients of active transcode sessions could not be read; only idle sessions expire in this run.', [
                'exception' => $failure,
            ]);
            $gone = [];
        }

        return array_values(array_filter($sessions, static fn (TranscodeSession $session): bool => $idle($session) || isset($gone[$session->getId()->toString()])));
    }

    /**
     * The sessions whose client has gone, by session ID.
     *
     * @param list<TranscodeSession> $sessions
     *
     * @return array<string, true>
     */
    private function gone(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $requestIds = $this->jobs->requestIds(array_map(static fn (TranscodeSession $session) => $session->getJobId(), $sessions));
        $clients = [];
        foreach ($sessions as $session) {
            $requestId = $requestIds[$session->getJobId()->toString()] ?? null;
            if ($requestId !== null) {
                $clients[$session->getId()->toString()] = [$session->getUserId(), $requestId];
            }
        }

        return $clients === [] ? [] : $this->clients->gone($clients, self::ABSENT_CLIENT_SECONDS);
    }
}
