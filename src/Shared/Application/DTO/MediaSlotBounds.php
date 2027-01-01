<?php

declare(strict_types=1);

namespace App\Shared\Application\DTO;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The largest video and audio slot counts a transcode deployment admits.
 *
 * The pooler's client limit is the only fixed resource bound on media work: web workers,
 * worker roles and media jobs all hold pooled client connections, and PgBouncer refuses
 * clients beyond its `max_client_conn`. The web and worker processes and the page job, for which
 * every deployment has a slot, hold a number fixed by the deployment size; what remains is left
 * for video and audio jobs, each opening its own connections.
 * Disc menus run on video slots, and the media worker keeps up to a fixed number of them parked
 * without a slot, so any video slot also reserves the parked menus' connections. A kind's
 * maximum is that remainder with the other kind at zero, and together the two kinds must fit
 * it as well.
 */
#[Exclude]
final readonly class MediaSlotBounds
{
    /** PgBouncer's `max_client_conn` in docker/postgres/pooler/pgbouncer.ini; a tooling test keeps the two equal. */
    public const int POOLER_CLIENT_LIMIT = 500;

    /** A web worker's control connection while it records a manual scheduler occurrence, beside its Doctrine pool. */
    public const int WEB_WORKER_DEDICATED_CONNECTIONS = 1;
    /** An ordinary consumer's Doctrine connection. */
    public const int ORDINARY_CONSUMER_CONNECTIONS = 1;
    /** The scheduled consumer's Doctrine and occurrence execution connections, and its console child's Doctrine connection. */
    public const int SCHEDULED_CONSUMER_CONNECTIONS = 3;
    /** One lease agent per worker unit, each on one control connection. */
    public const int LEASE_AGENT_CONNECTIONS = 2;
    /** The scheduler's Doctrine connection and its recovery, materializer, dispatch and authority control connections. */
    public const int SCHEDULER_CONNECTIONS = 5;
    /** The outbox relay's and the autoscaler's Doctrine connections, and the media manager's Doctrine and two authority connections. */
    public const int CONTROL_ROLE_CONNECTIONS = 5;
    /** A console command and the deployment controller an operator runs beside the deployment. */
    public const int OPERATOR_CONNECTIONS = 2;
    /** A video job's Doctrine, transcode ownership renewal and media authority connections. */
    public const int VIDEO_JOB_CONNECTIONS = 3;
    /** An audio job's Doctrine and media authority connections. */
    public const int AUDIO_JOB_CONNECTIONS = 2;
    /** Disc menu jobs the media worker keeps parked behind playing titles, holding no slot. */
    public const int PARKED_DISC_MENUS = 4;
    /** A disc menu job's Doctrine and media authority connections; on a slot it holds fewer than a video job. */
    public const int DISC_MENU_JOB_CONNECTIONS = 2;
    /** A page job's Doctrine and media authority connections. */
    public const int PAGE_JOB_CONNECTIONS = 2;

    /** Pooled client connections the web and worker processes and the page job hold. */
    public int $fixedClients;
    /** Pooled client connections left for video and audio jobs. */
    public int $mediaJobClients;
    public int $maximumVideoSlots;
    public int $maximumAudioSlots;

    public function __construct(int $webWorkers, int $doctrinePoolSlots, int $ordinaryConsumers)
    {
        $this->fixedClients = $webWorkers * ($doctrinePoolSlots + self::WEB_WORKER_DEDICATED_CONNECTIONS)
            + $ordinaryConsumers * self::ORDINARY_CONSUMER_CONNECTIONS
            + self::SCHEDULED_CONSUMER_CONNECTIONS
            + self::LEASE_AGENT_CONNECTIONS
            + self::SCHEDULER_CONNECTIONS
            + self::CONTROL_ROLE_CONNECTIONS
            + self::OPERATOR_CONNECTIONS
            + self::PAGE_JOB_CONNECTIONS;
        $this->mediaJobClients = self::POOLER_CLIENT_LIMIT - $this->fixedClients;
        if ($this->mediaJobClients < 0) {
            throw new \LogicException('Web and worker processes alone exceed the pooler client limit.');
        }
        $this->maximumVideoSlots = intdiv(max(0, $this->mediaJobClients - self::parkedDiscMenuConnections(1)), self::VIDEO_JOB_CONNECTIONS);
        $this->maximumAudioSlots = intdiv($this->mediaJobClients, self::AUDIO_JOB_CONNECTIONS);
    }

    /** @throws \InvalidArgumentException naming the bound the slots exceed */
    public function assertAccepts(int $videoSlots, int $audioSlots): void
    {
        foreach (['video' => [$videoSlots, $this->maximumVideoSlots, self::VIDEO_JOB_CONNECTIONS], 'audio' => [$audioSlots, $this->maximumAudioSlots, self::AUDIO_JOB_CONNECTIONS]] as $kind => [$slots, $maximum, $connections]) {
            if ($slots < 0) {
                throw new \InvalidArgumentException(sprintf('A transcode deployment requires zero or more %s slots.', $kind));
            }
            if ($slots > $maximum) {
                $parked = $kind === 'video' ? sprintf(', parked disc menus hold %d', self::parkedDiscMenuConnections(1)) : '';
                throw new \InvalidArgumentException(sprintf(
                    'A transcode deployment accepts at most %d %s slots: the pooler admits %d client connections, web and worker processes and the page job hold %d%s, and each %s job opens %d.',
                    $maximum, $kind, self::POOLER_CLIENT_LIMIT, $this->fixedClients, $parked, $kind, $connections,
                ));
            }
        }
        $needed = $this->mediaJobConnections($videoSlots, $audioSlots);
        if ($needed > $this->mediaJobClients) {
            throw new \InvalidArgumentException(sprintf(
                'A transcode deployment cannot run %d video and %d audio slots together: their jobs, parked disc menus included, open %d pooled client connections, more than the %d the pooler\'s %d leave after web and worker processes and the page job.',
                $videoSlots, $audioSlots, $needed, $this->mediaJobClients, self::POOLER_CLIENT_LIMIT,
            ));
        }
    }

    public function mediaJobConnections(int $videoSlots, int $audioSlots): int
    {
        return $videoSlots * self::VIDEO_JOB_CONNECTIONS + $audioSlots * self::AUDIO_JOB_CONNECTIONS
            + self::parkedDiscMenuConnections($videoSlots);
    }

    /** Without a video slot no disc menu runs, so none can park. */
    private static function parkedDiscMenuConnections(int $videoSlots): int
    {
        return $videoSlots > 0 ? self::PARKED_DISC_MENUS * self::DISC_MENU_JOB_CONNECTIONS : 0;
    }
}
