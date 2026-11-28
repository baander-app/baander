<?php

declare(strict_types=1);

namespace App\Session\Application\Service;

use App\Activity\Application\DTO\EpisodeAdvanceProgress;
use App\Activity\Application\Port\EpisodeAdvanceProgressPortInterface;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Application\Port\PlaybackStoreInterface;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class EpisodeAdvance
{
    public function __construct(
        private MemberViewingReadInterface $catalog,
        private LibraryReadScopeProviderInterface $scopes,
        private UserSettingsContractInterface $settings,
        private EpisodeAdvanceProgressPortInterface $progress,
        private WatchableTitlePortInterface $titles,
        private WatchMembershipPortInterface $parties,
        private PlaybackStoreInterface $store,
    ) {}

    /** @param array<string,mixed> $input
     * @param array<string,mixed> $endpoint
     */
    public function dispatch(
        ListeningSession $session,
        array $input,
        array $endpoint,
        bool $transferring,
        string $requestId,
        string $digest,
    ): void
    {
        if ($this->store->rememberRequest($session->getId()->toString(), $requestId, $digest)) {
            return;
        }
        if (($input['action'] ?? null) === 'cancel') {
            $this->admit($session, $input, $endpoint, false);
            return;
        }
        if (!isset($input['expectedRevision']) || !is_int($input['expectedRevision']) || $input['expectedRevision'] !== $session->revision()) {
            throw new ConflictException('Playback revision conflict.');
        }
        $payload = $this->admit($session, $input, $endpoint, $transferring || $this->store->hasPendingControl($session->getId()->toString()));
        if ($payload === null) {
            return;
        }
        $this->store->insertCommand([
            'id' => $requestId, 'session_id' => $session->getId()->toString(), 'user_id' => $session->getUserId()->toString(),
            'attempt_id' => $requestId, 'request_id' => $requestId, 'request_digest' => $digest,
            'incarnation_id' => $endpoint['id'], 'epoch' => (int) $endpoint['epoch'],
            'revision' => $session->revision(), 'type' => 'advance',
            'payload' => $payload + ['queue' => $session->getQueue(), 'currentTrackIndex' => $session->getCurrentTrackIndex()],
        ]);
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $endpoint
     * @return array<string,mixed>|null
     */
    public function admit(ListeningSession $session, array $input, array $endpoint, bool $busy): ?array
    {
        $this->assertGeneration($session, $input['sourceGeneration'] ?? null);
        if (($input['action'] ?? null) === 'cancel') {
            // Cancellation belongs to the viewing across transfers and cannot invalidate a pending command's revision.
            $session->cancelAutoplay();
            return null;
        }
        if ($endpoint['id'] !== $session->activeIncarnationId()?->toString() || !$endpoint['available']) {
            throw new ConflictException('Only the active runner can advance its episode.');
        }
        if ($busy) {
            throw new ConflictException('Automatic advance waits for playback reconciliation.');
        }
        if (($input['action'] ?? null) !== 'advance') {
            throw new InvalidArgumentException('Invalid episode advance action.');
        }
        $payload = $this->prepare($session, $input);
        $session->advanceRevision();
        return $payload;
    }

    /** @param array<string,mixed> $command */
    public function acknowledge(
        ListeningSession $session,
        array $command,
        string $outcome,
        ?float $position,
        string $incarnationId,
        bool $transferring,
        ?string $rejectionReason,
    ): void
    {
        if ($session->activeIncarnationId()?->toString() !== $incarnationId || $transferring) {
            throw new ConflictException('The advancing runner no longer owns playback.');
        }
        if (!in_array($outcome, ['applied', 'rejected'], true)) {
            throw new ConflictException('Unexpected episode advance acknowledgement.');
        }
        if ($outcome === 'rejected') {
            $session->advanceRevision();
        } else {
            $this->apply($session, $command['payload'], $position ?? throw new InvalidArgumentException('The applied episode cursor is required.'));
            $this->store->observe($incarnationId, 'playing', $session->getPosition());
        }
        $this->store->acknowledgeCommand($command['id'], $outcome, $rejectionReason);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function prepare(ListeningSession $session, array $input): array
    {
        $this->assertGeneration($session, $input['sourceGeneration'] ?? null);
        if ($session->viewing()['cancelled'] || $this->settings->setting($session->getUserId()->toString(), 'video.autoplay_next_episode')->value !== true) {
            throw new ConflictException('Automatic episode advance is disabled for this viewing.');
        }
        $source = $session->media();
        if ($source?->kind !== 'video' || $source->viewing?->titleKind !== 'episode') {
            throw new ConflictException('Automatic advance requires an episode viewing.');
        }
        $opened = $this->titles->forProgress($session->getUserId(), $source->publicId, 'episode', $source->viewing->titleId);
        if ($opened === null || $this->parties->isWatching($session->getUserId(), $opened->videoId)) {
            throw new ConflictException('Automatic episode advance requires available personal playback.');
        }
        $candidate = $this->catalog->successor(
            $session->getUserId(), $source->viewing->titleId, $source->publicId,
            $this->scopes->forUser($session->getUserId()),
        );
        $naturalEnd = ($input['naturalEnd'] ?? false) === true;
        $target = $naturalEnd ? ($candidate['fileEndSuccessor'] ?? null) : ($candidate['successor'] ?? null);
        if ($candidate === null || $target === null
            || ($input['targetEpisodeId'] ?? null) !== $target['titleId']
            || ($input['targetVideoId'] ?? null) !== $target['videoId']) {
            throw new ConflictException('The advertised successor is no longer available.');
        }
        if (!$naturalEnd && $candidate['creditsStartSeconds'] === null) {
            throw new ConflictException('This episode has no attributable credits boundary.');
        }
        $boundary = $naturalEnd ? ($candidate['sourceDurationSeconds'] ?? null) : $candidate['creditsStartSeconds'];
        if ($naturalEnd && ($boundary === null || $boundary <= 0)) {
            throw new ConflictException('The physical playback end cannot be verified.');
        }
        if ($boundary !== null && $session->getPosition() + 1.0 < $boundary) {
            throw new ConflictException('The active viewing has not reached its advance boundary.');
        }
        if (!$this->canRecord($session, $source->publicId, $source->viewing->titleId, PublicId::fromString($target['videoId']), PublicId::fromString($target['titleId']))) {
            throw new ConflictException('Automatic episode advance requires available personal playback.');
        }
        $sameFile = $source->publicId->toString() === $target['videoId'];
        $start = $candidate['successorStartSeconds'];
        if ($sameFile && ($naturalEnd || $start === null)) {
            throw new ConflictException('The next episode has no attributable internal start.');
        }
        $position = $sameFile ? max((float) $start, $session->getPosition()) : $target['positionSeconds'];

        return [
            'media' => ['kind' => 'video', 'publicId' => $target['videoId'], 'viewing' => ['titleKind' => 'episode', 'titleId' => $target['titleId']]],
            'position' => $position,
            'desiredState' => 'playing',
            'sameFile' => $sameFile,
            'sourceGeneration' => $session->viewing()['generation'],
            'sourceEpisodeId' => $naturalEnd ? $candidate['fileEndSourceEpisodeId'] : $source->viewing->titleId->toString(),
            'sourceVideoId' => $source->publicId->toString(),
            'sourceCompletionPositionSeconds' => $naturalEnd ? $session->getPosition() : null,
        ];
    }

    private function canRecord(ListeningSession $session, PublicId $sourceVideo, PublicId $sourceEpisode, PublicId $targetVideo, PublicId $targetEpisode): bool
    {
        $source = $this->titles->forProgress($session->getUserId(), $sourceVideo, 'episode', $sourceEpisode);
        $target = $this->titles->forProgress($session->getUserId(), $targetVideo, 'episode', $targetEpisode);
        if ($source === null || $target === null || $source->seriesId === null || $target->seriesId === null
            || !$source->seriesId->equals($target->seriesId) || $source->episodeId === null || $target->episodeId === null
            || $source->episodeId->equals($target->episodeId)) {
            return false;
        }

        return !$this->parties->isWatching($session->getUserId(), $source->videoId)
            && !$this->parties->isWatching($session->getUserId(), $target->videoId);
    }

    public function assertGeneration(ListeningSession $session, mixed $generation): void
    {
        if (!is_string($generation) || $session->viewing()['generation'] !== $generation) {
            throw new ConflictException('The episode viewing has changed.');
        }
    }

    /** @param array<string,mixed> $payload */
    public function apply(ListeningSession $session, array $payload, float $position): void
    {
        $this->assertGeneration($session, $payload['sourceGeneration']);
        if ($position < $payload['position']) {
            throw new ConflictException('The applied episode cursor precedes the chosen start.');
        }
        $target = PlaybackMedia::fromArray($payload['media']);
        $sourceVideo = PublicId::fromString($payload['sourceVideoId']);
        $sourceEpisode = PublicId::fromString($payload['sourceEpisodeId']);
        if ($this->canRecord($session, $sourceVideo, $sourceEpisode, $target->publicId, $target->viewing->titleId)) {
            $this->progress->acknowledge(new EpisodeAdvanceProgress(
                $session->getUserId(),
                $sourceVideo,
                $sourceEpisode,
                $target->publicId,
                $target->viewing->titleId,
                new DateTimeImmutable('now', new DateTimeZone('UTC')),
                $position,
                $payload['sourceCompletionPositionSeconds'] ?? null,
            ));
        }
        $session->control('load', $target, null, null, $position, PlaybackState::Playing);
        $session->beginViewing(advanced: true);
        $session->confirmControl(false, $position);
    }
}
