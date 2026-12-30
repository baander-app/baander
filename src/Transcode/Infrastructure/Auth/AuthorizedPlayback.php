<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Auth;

use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Application\DTO\DeploymentProfile;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Application\DTO\PlaybackEndReason;
use App\Transcode\Application\Exception\RequestedQualityUnavailableException;
use App\Transcode\Application\Exception\TranscodeSessionLimitException;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Port\EncodePresentationPort;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Port\PlaybackPortInterface;
use App\Transcode\Application\Service\TranscodeSessionShare;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SessionPriority;
use App\Transcode\Domain\ValueObject\SourceFrame;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class AuthorizedPlayback implements PlaybackPortInterface
{
    /**
     * How long a signing leaves a session's sign of life alone. Far below the
     * idle bound of stale-session expiry, so a paused player that signs every
     * second writes once an hour, and a playing one, whose reports already
     * renew the session every second, never writes here.
     */
    private const int SIGN_OF_LIFE_INTERVAL_SECONDS = 3600;

    public function __construct(
        private Security $security,
        private Connection $connection,
        private MessageBusInterface $commandBus,
        private ClockInterface $clock,
        private AllowedQualityTiersPortInterface $qualityTiers,
        private TranscodeSessionShare $share,
        private EncodePresentationPort $presentations,
        private MediaExecutionPolicyInterface $executionPolicy,
        private VideoQualityChoicesPortInterface $qualityChoices,
        private TranscodeStartupWait $startupWait,
        private DeploymentProfile $deploymentProfile = new DeploymentProfile(),
        private ?PartyPlaybackGrantPortInterface $parties = null,
    ) {}

    public function assertAccess(Uuid $videoId, ?PublicId $party = null): void
    {
        try {
            $this->assertOwnAccess($videoId);
        } catch (AccessDeniedException $refused) {
            // Only a request that names a party, and only once the user's own libraries refuse it.
            if ($party === null || $this->grant($videoId, $party) === null) {
                throw $refused;
            }
        }
    }

    public function partyGrant(Uuid $videoId, PublicId $party): PartyPlaybackGrant
    {
        return $this->grant($videoId, $party) ?? throw new AccessDeniedException('Video is not accessible.');
    }

    private function grant(Uuid $videoId, PublicId $party): ?PartyPlaybackGrant
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            throw new AccessDeniedException('Authentication required.');
        }

        return $this->parties?->grant(Uuid::fromString($user->getId()), $party, $videoId);
    }

    private function assertOwnAccess(Uuid $videoId): void
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            throw new AccessDeniedException('Authentication required.');
        }
        $params = ['videoId' => $videoId->toString()];
        $sql = 'SELECT 1 FROM videos v WHERE v.id = :videoId';
        if (!$this->security->isGranted('ROLE_ADMIN') && !$this->security->isGranted(LibraryReadScope::UNRESTRICTED_ROLE)) {
            $sql .= <<<'SQL'
                 AND (
                    EXISTS (
                        SELECT 1 FROM movie_video mv
                        JOIN movies m ON m.id = mv.movie_id
                        JOIN user_library_access a ON a.library_id = m.library_id
                        WHERE mv.video_id = v.id AND a.user_id = :userId
                    ) OR EXISTS (
                        SELECT 1 FROM video_placements placement
                        JOIN user_library_access access ON access.library_id = placement.library_id
                        WHERE placement.video_id = v.id AND access.user_id = :userId
                          AND (
                            placement.movie_id IS NOT NULL OR placement.extra_kind IS NOT NULL
                            OR EXISTS (
                                SELECT 1 FROM video_placement_episode episode
                                WHERE episode.placement_id = placement.id
                            )
                          )
                    ) OR EXISTS (
                        SELECT 1 FROM video_disc_titles title
                        JOIN library_disc_backups backup ON backup.id = title.disc_backup_id
                        JOIN user_library_access disc_access ON disc_access.library_id = backup.library_id
                        WHERE title.video_id = v.id AND backup.observed_present AND disc_access.user_id = :userId
                    )
                )
                SQL;
            $params['userId'] = $user->getId();
        }
        if ($this->connection->fetchOne($sql, $params) === false) {
            throw new AccessDeniedException('Video is not accessible.');
        }
    }

    public function findSessions(Uuid $videoId, string $requestId, array $jobIds): array
    {
        return $this->sessionsForJobs(
            $videoId,
            $requestId,
            array_map(
                static fn(PublicId $id): string => $id->toString(),
                $jobIds,
            ),
            false,
        );
    }

    /**
     * @param list<string> $jobIds
     * @return array<string, PublicId>
     */
    private function sessionsForJobs(Uuid $videoId, string $requestId, array $jobIds, bool $internalIds): array
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            throw new AccessDeniedException('Authentication required.');
        }
        if ($jobIds === []) {
            return [];
        }
        $selection = $internalIds ? ' AND j.id IN (:jobs)' : ' AND j.public_id IN (:jobs)';
        $rows = $this->connection->fetchAllAssociative(
            'SELECT j.public_id AS job_id, s.public_id AS session_id FROM transcode_sessions s'
            . ' JOIN transcode_jobs j ON j.id = s.job_id'
            . ' JOIN transcode_runtime_state r ON r.session_id = s.id AND r.job_id = j.id'
            . ' WHERE s.user_id = :user AND j.owner_user_id = :user AND s.video_id = :video AND j.video_id = :video'
            . ' AND j.request_id = :request AND r.request_id = :request'
            . $selection
            // An ended session is not held, also between its expiry and the removal of its job.
            . " AND j.status IN ('pending', 'in_progress', 'completed') AND s.state NOT IN ('cancelled', 'failed')"
            . ' ORDER BY j.height, j.public_id',
            ['user' => $user->getId(), 'video' => $videoId->toString(), 'request' => $requestId, 'jobs' => $jobIds],
            ['jobs' => ArrayParameterType::STRING],
        );
        $sessions = [];
        foreach ($rows as $row) {
            $sessions[$row['job_id']] = PublicId::fromString($row['session_id']);
        }
        return $sessions;
    }

    public function endReason(Uuid $videoId, string $requestId, array $jobIds): PlaybackEndReason
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            throw new AccessDeniedException('Authentication required.');
        }
        $rows = $jobIds === [] ? [] : $this->connection->fetchAllAssociative(
            'SELECT j.status AS job_status, r.outcome, s.state FROM transcode_jobs j'
            . ' LEFT JOIN transcode_runtime_state r ON r.job_id = j.id AND r.request_id = :request'
            . ' LEFT JOIN transcode_sessions s ON s.id = r.session_id AND s.user_id = :user'
            . ' WHERE j.public_id IN (:jobs) AND j.owner_user_id = :user AND j.video_id = :video AND j.request_id = :request',
            ['user' => $user->getId(), 'video' => $videoId->toString(), 'request' => $requestId,
                'jobs' => array_map(static fn(PublicId $id): string => $id->toString(), $jobIds)],
            ['jobs' => ArrayParameterType::STRING],
        );
        $failed = static fn(array $row): bool => $row['job_status'] === 'failed' || $row['state'] === 'failed'
            || in_array($row['outcome'], ['failed', 'refused'], true);
        // Expiry and a start that needs room release a job without cancelling it, and leave a finished
        // execution complete when they end its session. A cancelled job, or a cancelled session whose
        // finished execution was cancelled with it, was cancelled on purpose.
        $cancelled = static fn(array $row): bool => $row['job_status'] === 'cancelled'
            || ($row['job_status'] === 'completed' && $row['state'] === 'cancelled' && $row['outcome'] === 'cancelled');
        return match (true) {
            array_any($rows, $failed) => PlaybackEndReason::Failed,
            array_any($rows, $cancelled) => PlaybackEndReason::Cancelled,
            // Jobs that are gone, or released and waiting for cleanup.
            default => PlaybackEndReason::Expired,
        };
    }

    public function touchSessions(array $sessionIds, int $minimumAgeSeconds = self::SIGN_OF_LIFE_INTERVAL_SECONDS): void
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            throw new AccessDeniedException('Authentication required.');
        }
        if ($sessionIds === []) {
            return;
        }
        if ($minimumAgeSeconds < 0) {
            throw new \InvalidArgumentException('The sign-of-life age cannot be negative.');
        }
        $now = $this->clock->now();
        // Only a session whose sign of life has aged is written. A session a
        // playback report just renewed does not match and is not locked, so
        // signing takes no row lock beside a running playback control.
        $this->connection->executeStatement(
            'UPDATE transcode_sessions SET updated_at = :now'
            . ' WHERE public_id IN (:sessions) AND user_id = :user AND updated_at < :aged',
            [
                'now' => $now,
                'aged' => $now->modify(sprintf('-%d seconds', $minimumAgeSeconds)),
                'sessions' => array_map(static fn(PublicId $id): string => $id->toString(), $sessionIds),
                'user' => $user->getId(),
            ],
            [
                'now' => Types::DATETIME_IMMUTABLE,
                'aged' => Types::DATETIME_IMMUTABLE,
                'sessions' => ArrayParameterType::STRING,
            ],
        );
    }

    public function start(
        Uuid $videoId,
        string $requestId,
        ?int $audioStreamIndex = null,
        int $audioOffsetMs = 0,
        ?string $qualityTier = null,
        ?string $selectedSubtitleKey = null,
        int $subtitleOffsetMs = 0,
        ?string $selectedSubtitleRevision = null,
        ?PublicId $party = null,
        float $position = 0.0,
        string $status = 'running',
    ): array {
        if (!is_finite($position) || $position < 0.0 || !in_array($status, ['running', 'paused'], true)) {
            throw new \InvalidArgumentException('Invalid playback start position or status.');
        }
        $grant = $party === null ? null : $this->partyGrant($videoId, $party);
        if ($grant === null) {
            $this->assertAccess($videoId);
        }
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            throw new AccessDeniedException('Authentication required.');
        }
        $userId = Uuid::fromString($user->getId());
        $tiers = $qualityTier === null ? $this->automaticTiers($videoId, $userId, $requestId) : [$this->manualTier($videoId, $qualityTier)];
        // Each tier is admitted in a transaction of its own, so the whole start must fit before the first.
        $held = $this->share->assertRoomFor($userId, $videoId, $requestId, array_map(static fn (QualityTier $tier): string => $tier->name, $tiers));
        $commands = array_map(static fn (QualityTier $tier): CreateTranscodeSessionCommand => new CreateTranscodeSessionCommand(
            userId: $userId,
            videoId: $videoId,
            qualityTier: $tier,
            audioProfile: AudioProfile::streamingStereo(),
            priority: SessionPriority::Normal,
            audioLanguages: [],
            requestId: $requestId,
            audioStreamIndex: $audioStreamIndex,
            audioOffsetMs: $audioOffsetMs,
            selectedSubtitleKey: $selectedSubtitleKey,
            subtitleOffsetMs: $subtitleOffsetMs,
            selectedSubtitleRevision: $selectedSubtitleRevision,
            awaitAcceptance: false,
            party: $grant,
            startPosition: $position,
            startStatus: $status,
        ), $tiers);
        // Every tier selects its presentation, after the policy check the handler makes first, before the
        // first tier makes room: a start refused for its library confinement or its probe ends no session.
        $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);
        $commands = array_map(fn (CreateTranscodeSessionCommand $command): CreateTranscodeSessionCommand => $command->withPresentation($this->presentations->select($command)), $commands);
        $sessions = [];
        $created = [];
        foreach ($commands as $command) {
            try {
                $envelope = $this->commandBus->dispatch($command);
            } catch (\Throwable $failure) {
                if (HandlerFailure::cause($failure) instanceof TranscodeSessionLimitException) {
                    // Another start of the user took the room after the check; the tiers this start created end too.
                    $this->share->withdraw($created);
                }
                throw $failure;
            }
            $session = $envelope->last(HandledStamp::class)?->getResult();
            if (!$session instanceof TranscodeSession) {
                throw new \LogicException('Video admission did not return a playback session.');
            }
            if (!array_any($held, static fn (Uuid $id): bool => $id->equals($session->getId()))) {
                $created[] = $session->getId();
            }
            $sessions[] = $session;
        }
        // Every tier is admitted before any is awaited, so workers accept them in parallel.
        $this->startupWait->await($sessions, $requestId);
        $jobIds = array_map(static fn (TranscodeSession $session): string => $session->getJobId()->toString(), $sessions);
        return $this->sessionsForJobs($videoId, $requestId, $jobIds, true);
    }

    /** @return list<QualityTier> */
    private function automaticTiers(Uuid $videoId, Uuid $userId, string $requestId): array
    {
        $source = $this->sourceFrame($videoId) ?? throw new TranscodeStartupUnavailableException();
        $framed = static fn(QualityTier $tier): QualityTier => $tier->framing($source->width, $source->height, $source->sampleAspectRatio);
        $fits = static fn(QualityTier $tier): bool => $framed($tier)->fitsSource($source->width, $source->height);
        // A source below 720 lines also starts at its own 480p tier, which the larger ladder skips.
        $ladder = $fits(QualityTier::p720())
            ? [QualityTier::p360(), QualityTier::p720(), QualityTier::p1080()]
            : [QualityTier::p360(), QualityTier::p480()];
        $tiers = array_filter($ladder, $fits)
            |> (static fn(array $tiers): array => array_map($framed, $tiers))
            |> array_values(...);
        if ($tiers === []) {
            $tiers = [$framed(QualityTier::p360())];
        }
        // Each tier is a session of the user's share, and so is the player's open disc menu, so a share
        // below the tier count admits fewer renditions rather than refusing every automatic start.
        $tierLimit = min($this->deploymentProfile->videoEncoderSlots, $this->share->automaticTierRoom($userId, $requestId));

        return array_slice($tiers, 0, max(1, $tierLimit));
    }

    public function availableTier(Uuid $videoId, string $quality): QualityTier
    {
        $requested = RequestedQuality::fromString($quality);
        $source = $this->sourceFrame($videoId) ?? new SourceFrame(0, 0);
        if ($requested->isSource()) {
            return $this->sourceTier($source);
        }
        $tier = QualityTier::fromString($requested->id)->framing($source->width, $source->height, $source->sampleAspectRatio);
        $lowest = $tier->equals(QualityTier::ladder()[0]) && in_array($tier->name, $this->qualityTiers->qualifiedTierNames(), true);

        return $lowest || $this->offers($source, $tier->name) ? $tier : throw RequestedQualityUnavailableException::for($tier->name);
    }

    /**
     * The tier a start names. A tier the source does not fit, one the quality policy does not qualify,
     * which includes a frame larger than the worker's encoder takes, and a source quality that cannot
     * be encoded are refused as sourceTier() refuses: the refusal holds until the video, the policy or
     * the worker's encoder changes.
     */
    private function manualTier(Uuid $videoId, string $qualityTier): QualityTier
    {
        $requested = RequestedQuality::fromString($qualityTier);
        $source = $this->sourceFrame($videoId) ?? new SourceFrame(0, 0);
        if (!$this->offers($source, $requested->id)) {
            throw RequestedQualityUnavailableException::for($requested->id);
        }

        return $requested->isSource()
            ? $this->sourceTier($source)
            : QualityTier::fromString($requested->id)->framing($source->width, $source->height, $source->sampleAspectRatio);
    }

    /**
     * The source quality encodes the source's frame under the rule delivery applies: the quality policy
     * qualifies the tier its bitrates come from, chosen by the frame's pixel count rather than its
     * height, and the worker's encoder takes the frame. A refusal
     * holds until the policy or the worker's encoder changes, so it is a client error rather than a
     * startup to retry, and it comes before any session gives way.
     */
    private function sourceTier(SourceFrame $source): QualityTier
    {
        if (!$this->qualityChoices->encodesSource($source->width, $source->height)) {
            throw RequestedQualityUnavailableException::for(RequestedQuality::SOURCE);
        }

        return QualityTier::source($source->width, $source->height);
    }

    private function offers(SourceFrame $source, string $quality): bool
    {
        $choices = $this->qualityChoices->choices($source->width, $source->height, $source->sampleAspectRatio);

        return array_any($choices, static fn(array $choice): bool => $choice['id'] === $quality);
    }

    /** The source's frame, 0 for a side the video does not record; null when there is no such video. */
    private function sourceFrame(Uuid $videoId): ?SourceFrame
    {
        $source = $this->connection->fetchAssociative(
            "SELECT width, height, probe->>'sampleAspectRatio' AS sample_aspect_ratio FROM videos WHERE id = :videoId",
            ['videoId' => $videoId->toString()],
        );

        return $source === false
            ? null
            : new SourceFrame((int) $source['width'], (int) $source['height'], (float) ($source['sample_aspect_ratio'] ?? 1.0));
    }
}
