<?php

declare(strict_types=1);

namespace App\Session\Application\Service;

use App\Session\Application\Port\PlaybackCoordinationInterface;
use App\Session\Application\DTO\PlaybackDestinationKind;
use App\Session\Application\DTO\PlaybackRejectionReason;
use App\Session\Application\Port\PlaybackStoreInterface;
use App\Session\Application\Port\PlaybackOperation;
use App\Session\Domain\Model\Playback\PlaybackCommandType;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackRate;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Session\Domain\Model\Playback\ObservedPlaybackState;
use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Domain\Model\Playback\PlaybackTransfer;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use InvalidArgumentException;

final readonly class PlaybackCoordinator implements PlaybackCoordinationInterface
{
    /** Controls that can start playback on the runner that executes them. */
    private const array STARTING_CONTROLS = ['play', 'load', 'seek', 'advance', 'subtitle'];

    public function __construct(
        private PlaybackStoreInterface $store,
        private TransactionPortInterface $transactions,
        private PlaybackMediaAccessInterface $mediaAccess,
        private ?EpisodeAdvance $episodeAdvance = null,
        private ?VideoSubtitleInventoryPort $subtitles = null,
        private ?MediaReadScopeProviderInterface $scopes = null,
    ) {}

    public function execute(Uuid $userId, PlaybackOperation $operation, #[\SensitiveParameter] array $input, ?string $endpointCapability = null): array
    {
        try {
            return $this->coordinate($userId, $operation, $input, $endpointCapability);
        } catch (\DomainException $error) {
            throw new ConflictException($error->getMessage(), previous: $error);
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException($error->getMessage(), previous: $error);
        }
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function coordinate(Uuid $userId, PlaybackOperation $operation, #[\SensitiveParameter] array $input, ?string $endpointCapability): array
    {
        $owner = $userId->toString();
        $incarnationId = isset($input['incarnationId']) ? $this->uuid($input, 'incarnationId') : null;
        $endpoint = null;
        if (in_array($operation, [PlaybackOperation::Acknowledge, PlaybackOperation::Observe, PlaybackOperation::Close, PlaybackOperation::Override, PlaybackOperation::Advance], true)
            || (in_array($operation, [PlaybackOperation::Snapshot, PlaybackOperation::Control], true) && $incarnationId !== null)) {
            if ($incarnationId === null || $endpointCapability === null || $endpointCapability === '') {
                throw new ConflictException('An endpoint capability is required.');
            }
            $endpoint = $this->store->endpoint($owner, $incarnationId, $endpointCapability);
        }
        $registration = null;
        $result = $this->transactions->run(function () use ($userId, $owner, $operation, $input, $endpoint, $incarnationId, &$registration): array {
            $session = $this->store->lockSession($owner);
            $lockedRevision = $session->revision();
            if ($operation === PlaybackOperation::RecoverLocal) {
                return $this->recoverLocal($session, $input);
            }
            $before = serialize($session->getState());
            $transfer = $this->openTransfer($session);
            if ($transfer !== null && $this->cannotFinish($transfer, $endpoint)) {
                $this->expireTransfer($session, $transfer);
                $transfer = $this->openTransfer($session);
            }
            $this->expireControl($session);
            switch ($operation) {
                case PlaybackOperation::Endpoint:
                    $registration = $this->registerEndpoint($session, $owner, $input, $transfer);
                    break;
                case PlaybackOperation::Transfer:
                    $requestId = $this->uuid($input, 'requestId');
                    if ($this->replayRequest($session, $requestId, $operation, $input)) {
                        break;
                    }
                    if ($this->store->hasPendingControl($session->getId()->toString())) {
                        throw new ConflictException('The device that has playback has not answered the last request yet. Try again in a moment.');
                    }
                    $this->expectRevision($session, $input);
                    if ($transfer !== null) {
                        throw new ConflictException('Another playback transfer is still being reconciled.');
                    }
                    // A runner that is provably gone and idle is no source: the target starts directly.
                    $this->releaseGoneRunner($session, $transfer);
                    $target = $this->store->endpoint($owner, $this->uuid($input, 'targetIncarnationId'));
                    if (!$target['available']) {
                        throw new ConflictException('The destination is unavailable.');
                    }
                    $started = $this->startedTitle($userId, $session, $input);
                    PlaybackTransferMedia::authorize($started ?? $session, $target['capabilities'], $this->mediaAccess);
                    if ($started === null && $session->media()?->selectedSubtitleKey !== null) {
                        $this->subtitleMedia($userId, $session->media());
                    }

                    $sourceId = $session->activeIncarnationId()?->toString();
                    $desired = ($started ?? $session)->desiredState()->value;
                    $transfer = ['id' => (new Uuid())->toString(), 'session_id' => $session->getId()->toString(), 'user_id' => $owner,
                        'request_id' => $requestId, 'request_digest' => PlaybackRequestIdentity::digest($operation, $input), 'source_incarnation_id' => $sourceId,
                        'target_incarnation_id' => $target['id'], 'desired_state' => $desired];
                    if ($sourceId === $target['id'] && $started === null) {
                        $transfer += ['state' => 'committed', 'position' => $session->getPosition(), 'revision' => $session->revision()];
                        $this->store->saveTransfer($transfer);
                        break;
                    }
                    // A runner that starts another title is asked as any target is, and nobody else has to stop.
                    if ($sourceId === $target['id'] || ($sourceId !== null && $this->goneAndStopped($this->store->endpoint($owner, $sourceId)))) {
                        $transfer['source_incarnation_id'] = null;
                    }
                    $session->selectDestination(Uuid::fromString($target['destination_id']));
                    $this->persistTransfer(
                        $session,
                        $transfer,
                        PlaybackTransfer::begin($transfer['id'], $transfer['source_incarnation_id'], $target['id'], $desired, (float) ($started ?? $session)->getPosition()),
                        $started === null ? null : ['startsTitle' => true] + self::contents($started),
                    );
                    break;
                case PlaybackOperation::Acknowledge:
                    $this->acknowledge($session, $input, $endpoint, $transfer);
                    // The answer is a report as well, for a registration that the question had shortened.
                    $this->store->renewPresence($endpoint['id']);
                    break;
                case PlaybackOperation::Observe:
                    $state = $input['observedState'] ?? null;
                    if (!in_array($state, ['playing', 'paused', 'stopped', 'unknown'], true)) {
                        throw new InvalidArgumentException('Invalid observed playback state.');
                    }
                    $position = $this->position($input);
                    $observedVolume = array_key_exists('volume', $input) ? $this->volume($input) : null;
                    if ($observedVolume !== null && !in_array('volume', $endpoint['capabilities'], true)) {
                        throw new ConflictException('The destination does not support volume control.');
                    }
                    $observedRate = array_key_exists('rate', $input) ? PlaybackRate::fromInput($input['rate']) : null;
                    $this->store->observe($endpoint['id'], $state, $position, $observedVolume);
                    if ($session->activeIncarnationId()?->toString() === $endpoint['id'] && $transfer === null && !$this->store->hasPendingControl($session->getId()->toString())) {
                        $this->expectRevision($session, $input);
                        if ($state === 'stopped' && $session->desiredState() !== PlaybackState::Stopped) {
                            // A runner that stops without being told to has lost its playback, as after
                            // an outage that outlived its registration. Its own stop report is the proof
                            // its silence needs: the session continues without an executor, so the same
                            // browser can start again. A deliberate stop keeps its runner and selection
                            // for as long as that runner stays registered.
                            $session->releaseStoppedRunner($position);
                        } else {
                            $session->observePlayback(ObservedPlaybackState::from($state), $position, $observedRate);
                        }
                    }
                    break;
                case PlaybackOperation::Control:
                    $requestId = $this->uuid($input, 'requestId');
                    if ($this->replayRequest($session, $requestId, $operation, $input)) {
                        break;
                    }
                    // Expiry may advance the revision inside this transaction and roll back on refusal.
                    $expectedRevision = $input['expectedRevision'] ?? null;
                    $refusalDetails = is_int($expectedRevision) && $expectedRevision < $lockedRevision
                        ? ['reason' => 'playback_control_stale_revision']
                        : [];
                    if ($transfer !== null) {
                        throw new ConflictException('Playback controls wait for transfer reconciliation.', $refusalDetails);
                    }
                    $this->expectRevision($session, $input, $refusalDetails);
                    $action = $input['action'] ?? null;
                    if (!in_array($action, PlaybackCommandType::CONTROLS, true)) {
                        throw new InvalidArgumentException('Invalid playback action.');
                    }
                    $pending = $this->store->pendingControl($session->getId()->toString());
                    if ($pending !== null) {
                        if ($action !== 'stop') {
                            throw new ConflictException('The device that has playback has not answered the last request yet. Try again in a moment.');
                        }
                        do {
                            $this->supersedeControl($session, $pending);
                            $pending = $this->store->pendingControl($session->getId()->toString());
                        } while ($pending !== null);
                    } else {
                        // The request already passed the revision check, so the release cannot refuse it.
                        // The control is then retained without a runner, as for a session nobody plays.
                        $this->releaseGoneRunner($session, $transfer);
                    }
                    $selectedMedia = isset($input['media']) ? PlaybackMedia::fromInput($input['media']) : null;
                    if ($selectedMedia?->selectedSubtitleKey !== null) {
                        $selectedMedia = $this->subtitleMedia($userId, $selectedMedia);
                    }
                    if ($action === 'subtitle') {
                        if ($selectedMedia === null || !$selectedMedia->matches($session->media()) || $selectedMedia->viewing?->toArray() !== $session->media()?->viewing?->toArray()) {
                            throw new ConflictException('The video subtitle target has changed.');
                        }
                    }
                    $runner = $session->activeIncarnationId() === null
                        ? null
                        : $this->store->endpoint($owner, $session->activeIncarnationId()->toString());
                    if ($runner !== null && $selectedMedia !== null) {
                        PlaybackTransferMedia::assertPlays($runner['capabilities'], $selectedMedia);
                    }
                    $rate = array_key_exists('rate', $input) ? PlaybackRate::fromInput($input['rate']) : null;
                    $previousQueue = $session->getQueue();
                    $session->control(
                        $action,
                        $selectedMedia,
                        $input['queue'] ?? null,
                        $input['currentTrackIndex'] ?? null,
                        array_key_exists('position', $input) ? $this->position($input) : null,
                        isset($input['desiredState']) ? (PlaybackState::tryFrom($input['desiredState']) ?? throw new InvalidArgumentException('Invalid desired state.')) : null,
                        array_key_exists('volume', $input) ? $this->volume($input) : null,
                        $rate,
                    );
                    if ($action === 'load') {
                        $session->beginViewing();
                    }
                    if (in_array($action, ['play', 'load', 'seek'], true) || isset($input['media']) || isset($input['queue'])) {
                        if ($session->media() !== null) {
                            PlaybackTransferMedia::assertAccess($userId, $session->media(), $this->mediaAccess);
                        }
                        $this->assertQueuePlayable($userId, $session, $previousQueue);
                    }
                    // What a volume, subtitle or rate command says beside the session's contents.
                    $extra = match ($action) {
                        'volume' => ['volume' => $this->volume($input)],
                        'subtitle' => ['persistSubtitlePreference' => $input['persistSubtitlePreference'] ?? true],
                        'rate' => ['rate' => $rate],
                        default => [],
                    };
                    if ($runner !== null) {
                        if ($action === 'volume' && !in_array('volume', $runner['capabilities'], true)) {
                            throw new ConflictException('The destination does not support volume control.');
                        }
                        if (!$runner['available'] && $action !== 'stop') {
                            throw new ConflictException('The device that has playback does not answer, and it may still be playing.');
                        }
                        $this->enqueue(
                            $session,
                            $requestId,
                            $requestId,
                            $runner['id'],
                            $action,
                            PlaybackRequestIdentity::digest($operation, $input),
                            $requestId,
                            $extra,
                        );
                    } else {
                        if ($action === 'volume') {
                            throw new ConflictException('No active destination supports volume control.');
                        }
                        if ($rate !== null && $action === 'rate') {
                            $session->changeRate($rate);
                        }
                        $this->enqueue($session, $requestId, $requestId, null, $action, PlaybackRequestIdentity::digest($operation, $input), $requestId, $extra);
                    }
                    break;
                case PlaybackOperation::Advance:
                    $advance = $this->episodeAdvance ?? throw new ConflictException('Episode advance is unavailable.');
                    $advance->dispatch(
                        $session,
                        $input,
                        $endpoint,
                        $transfer !== null,
                        $this->uuid($input, 'requestId'),
                        PlaybackRequestIdentity::digest($operation, $input),
                    );
                    break;
                case PlaybackOperation::Reconcile:
                    $this->expectRevision($session, $input);
                    if ($transfer === null || $transfer['state'] !== 'uncertain') {
                        throw new ConflictException('No uncertain transfer needs reconciliation.');
                    }
                    $this->store->cancelCommands($transfer['id']);
                    $session->advanceRevision();
                    $this->persistTransfer($session, $transfer, $this->model($transfer));
                    break;
                case PlaybackOperation::Close:
                    $this->closeEndpoint($session, $input, $endpoint, $transfer);
                    break;
                case PlaybackOperation::Override:
                    $this->acceptOverride($session, $input, $endpoint, $transfer);
                    break;
                case PlaybackOperation::Snapshot:
                    $this->releaseGoneRunner($session, $transfer);
                    break;
                default:
                    throw new InvalidArgumentException('Unknown playback operation.');
            }
            if (serialize($session->getState()) !== $before) {
                $this->store->saveSession($session);
            }
            // An endpoint that reported its close is shown no commands: none is left for it.
            $snapshot = $this->store->snapshot($session, $operation === PlaybackOperation::Close ? null : $incarnationId);
            if (in_array($operation, [PlaybackOperation::Control, PlaybackOperation::Override, PlaybackOperation::Advance], true)) {
                $command = $this->store->requestedCommand($session->getId()->toString(), $this->uuid($input, 'requestId'));
                if ($command !== null) {
                    $snapshot['requestResult'] = [
                        'requestId' => $command['request_id'],
                        'commandId' => $command['id'],
                        'outcome' => $command['outcome'],
                        'rejectionReason' => $command['rejection_reason'] ?? null,
                    ];
                }
            }
            if ($operation === PlaybackOperation::Transfer) {
                $requestedTransfer = $this->store->requestedTransfer($session->getId()->toString(), $this->uuid($input, 'requestId'));
                if ($requestedTransfer !== null) {
                    $snapshot['transferResult'] = [
                        'requestId' => $requestedTransfer['request_id'],
                        'attemptId' => $requestedTransfer['id'],
                        'state' => $requestedTransfer['state'],
                        'rejectionReason' => $requestedTransfer['rejection_reason'],
                    ];
                }
            }
            return $snapshot;
        });
        if ($registration !== null) {
            $result['endpoint'] = $registration;
        }
        return $result;
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function recoverLocal(ListeningSession $session, #[\SensitiveParameter] array $input): array
    {
        $incarnation = $this->uuid($input, 'incarnationId');
        $tab = $this->uuid($input, 'tabId');
        $credential = $input['recoveryCredential'] ?? null;
        if (!is_string($credential) || preg_match('/^[0-9a-f]{64}$/D', $credential) !== 1) {
            throw new InvalidArgumentException('A local recovery credential is required.');
        }
        $record = $this->store->localRecovery($session->getUserId()->toString(), $incarnation, $tab, $credential);
        if ($record['recovery_result'] !== null) {
            return $this->store->snapshot($session, null) + ['recoveryResult' => $record['recovery_result']];
        }
        $checkpoint = $this->checkpoint($input['checkpoint'] ?? null, 'Invalid local recovery checkpoint.');
        if ($this->releaseIncarnation($session, $incarnation, $checkpoint, $this->openTransfer($session))) {
            $this->store->saveSession($session);
        }
        $result = ['incarnationId' => $incarnation, 'outcome' => 'recovered', 'revision' => $session->revision()];
        $this->store->completeLocalRecovery($incarnation, $result);
        return $this->store->snapshot($session, null) + ['recoveryResult' => $result];
    }

    /**
     * Registers an endpoint of a page and settles the session for the earlier incarnations of its tab.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $transfer
     * @return array<string,mixed> The registration.
     */
    private function registerEndpoint(ListeningSession $session, string $owner, array $input, ?array $transfer): array
    {
        $input['deviceId'] = $this->uuid($input, 'deviceId');
        $input['endpointId'] = $this->uuid($input, 'endpointId');
        $pageId = $this->pageIdentity($input);
        $input['pageId'] = $pageId;
        $registration = $this->store->register($owner, $input);
        $earlierPages = $pageId === null ? [] : $this->earlierPagesOfTab($session, $transfer, $registration);
        $samePage = array_filter($earlierPages, static fn(array $earlier): bool => $earlier['page_id'] === $pageId);
        $otherPages = array_filter($earlierPages, static fn(array $earlier): bool => $earlier['page_id'] !== $pageId);
        // The same page registering again is one live document that never stopped answering
        // for its players, as after its socket was replaced. Its new incarnation takes the
        // earlier one's place and its unanswered commands; nothing is released and the
        // revision stands, because an answer is accepted only at its command's own revision.
        foreach ($samePage as $earlier) {
            if ($session->activeIncarnationId()?->toString() === $earlier['id']) {
                $session->succeedRunner(Uuid::fromString($registration['incarnationId']));
            }
            $this->store->succeedIncarnation($earlier['id'], $registration['incarnationId'], (int) $registration['epoch']);
        }
        // Registering a tab again retires its previous incarnation. The answer to the
        // registration must already show a runner that this proves gone as released, or the
        // tab would refuse its own first Play until the next relayed snapshot.
        $this->releaseGoneRunner($session, $transfer);
        // A tab holds one live document at a time, so a registration from another page
        // proves the earlier page gone, whatever the session last knew about it. The
        // proofs above run first: what they release keeps the state it confirmed.
        foreach ($otherPages as $earlier) {
            $this->releaseAndRetire($session, $earlier['id'], $this->openTransfer($session), stopped: true);
        }
        return $registration;
    }

    /**
     * The endpoint says, with its own capability, that it is going away and that its players have
     * stopped. Its registration ends here, so nobody waits for a lapse, and its report is the proof
     * of silence the release needs. The proofs run first: what they release keeps the state it
     * confirmed. A report for an incarnation the session no longer names changes only that
     * incarnation's row, and a repeated report changes nothing.
     *
     * The page may have registered again as itself after it prepared the report, so that a successor
     * holds its place at the same revision. While the session still stands at the revision the
     * report describes, nothing has run since the page stopped, and the report speaks for that
     * successor too. A successor that acted since has moved the session on and keeps its place.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $endpoint
     * @param array<string,mixed>|null $transfer
     */
    private function closeEndpoint(ListeningSession $session, array $input, array $endpoint, ?array $transfer): void
    {
        $checkpoint = $this->checkpoint($input['checkpoint'] ?? null, 'Invalid close report checkpoint.');
        $this->store->retireIncarnation($endpoint['id'], stopped: true, position: $checkpoint['position']);
        $this->releaseGoneRunner($session, $transfer);
        $this->releaseIncarnation($session, $endpoint['id'], $checkpoint, $transfer);
        // Every release that changes the session advances its revision, so an unchanged revision
        // also means the open transfer is still as it was read.
        if ($session->revision() !== $checkpoint['revision']) {
            return;
        }
        foreach ($this->successorsOfPage($session, $transfer, $endpoint) as $successor) {
            $this->store->retireIncarnation($successor, stopped: true, position: $checkpoint['position']);
            $this->releaseIncarnation($session, $successor, $checkpoint, $transfer);
        }
    }

    /**
     * The incarnations the session names that registered later from the same tab and the same page
     * as the given one. An incarnation without a page identity has no successor.
     *
     * @param array<string,mixed>|null $transfer
     * @param array<string,mixed> $endpoint
     * @return list<string>
     */
    private function successorsOfPage(ListeningSession $session, ?array $transfer, array $endpoint): array
    {
        if (($endpoint['page_id'] ?? null) === null) {
            return [];
        }
        $owner = $session->getUserId()->toString();
        $samePage = function (string $incarnationId) use ($owner, $endpoint): bool {
            if ($incarnationId === $endpoint['id']) {
                return false;
            }
            $named = $this->store->endpoint($owner, $incarnationId);
            return $named['destination_id'] === $endpoint['destination_id'] && $named['page_id'] === $endpoint['page_id'];
        };
        return array_values(array_filter($this->namedIncarnations($session, $transfer), $samePage));
    }

    /**
     * The incarnations the session names: the target and the source of its open transfer and its
     * runner, in that order, each once.
     *
     * @param array<string,mixed>|null $transfer
     * @return list<string>
     */
    private function namedIncarnations(ListeningSession $session, ?array $transfer): array
    {
        return [$transfer['target_incarnation_id'] ?? null, $transfer['source_incarnation_id'] ?? null, $session->activeIncarnationId()?->toString()]
            |> array_filter(...)
            |> array_unique(...)
            |> array_values(...);
    }

    /**
     * Takes a playback override from a registered tab. The override is one row of the command
     * ledger, stored already settled: it gives the request its replay and its result, is addressed
     * to the incarnation whose hold ended, and is no acknowledgement that could later pass as proof
     * of anything.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $endpoint
     * @param array<string,mixed>|null $transfer
     */
    private function acceptOverride(ListeningSession $session, array $input, array $endpoint, ?array $transfer): void
    {
        $requestId = $this->uuid($input, 'requestId');
        if ($this->replayRequest($session, $requestId, PlaybackOperation::Override, $input)) {
            return;
        }
        $this->expectRevision($session, $input);
        if (!$endpoint['available']) {
            throw new ConflictException('Connect this browser before playing here.');
        }
        $overridden = $this->override($session, $transfer);
        $this->enqueue($session, $requestId, $requestId, $overridden, 'stop', PlaybackRequestIdentity::digest(PlaybackOperation::Override, $input), $requestId);
        $this->store->acknowledgeCommand($requestId, 'overridden');
    }

    /**
     * Settles the session for one incarnation that will not answer again, wherever the session still
     * names it. Its unanswered commands are closed. As the runner, or as the source of a transfer whose
     * target was not yet asked to start, it leaves the session paused without a runner. As the target
     * of a transfer it fails the transfer, and the source keeps the session unless it is gone as well.
     * As the source of a transfer whose target was asked to start it changes nothing: the transfer goes
     * on. The cursor is the given checkpoint's where it describes the session as it stands, and the
     * one last recorded otherwise.
     *
     * @param array{media:?PlaybackMedia,currentTrackIndex:int,revision:int,position:float}|null $checkpoint
     * @param array<string,mixed>|null $transfer The session's open transfer as it stands now.
     * @return bool Whether the session changed. The caller saves it.
     */
    private function releaseIncarnation(ListeningSession $session, string $incarnation, ?array $checkpoint, ?array $transfer): bool
    {
        $owner = $session->getUserId()->toString();
        $source = $transfer !== null && $transfer['source_incarnation_id'] === $incarnation;
        $target = $transfer !== null && $transfer['target_incarnation_id'] === $incarnation;
        $active = $session->activeIncarnationId()?->toString() === $incarnation;
        $preserveTarget = $source && in_array($transfer['state'], ['starting', 'uncertain'], true);
        $this->store->supersedeIncarnationCommands($incarnation);
        if ($preserveTarget || !($source || $target || ($transfer === null && $active))) {
            return false;
        }
        $targetPreparing = $target && !$active && $transfer['state'] === 'preparing';
        if ($transfer !== null) {
            $this->store->cancelCommands($transfer['id']);
            $transfer['state'] = 'failed';
        }
        if ($targetPreparing) {
            // Nothing was handed over yet, so whoever ran playback still does.
            $this->fallBackToRunner($session);
            $session->advanceRevision();
        } else {
            $sourceId = $target ? $transfer['source_incarnation_id'] : null;
            $sourceEndpoint = $sourceId === null ? null : $this->store->endpoint($owner, $sourceId);
            // A source that is itself recorded gone and stopped does not get the session back.
            $keepSource = $sourceEndpoint !== null && !$this->goneAndStopped($sourceEndpoint);
            $sourceStopped = !$keepSource || $this->store->sourceQuiesced($transfer['id']);
            if ($checkpoint === null) {
                $session->releaseGoneIncarnation(!$keepSource, $sourceStopped);
            } else {
                $session->recoverLocalRunner($checkpoint['media'], $checkpoint['currentTrackIndex'], $checkpoint['revision'], $checkpoint['position'], !$keepSource, $sourceStopped);
            }
            if ($keepSource) {
                $session->restoreSelection(Uuid::fromString($sourceEndpoint['destination_id']));
                if (!$sourceStopped) {
                    $obligation = (new Uuid())->toString();
                    $this->enqueue($session, $obligation, $obligation, $sourceId, 'stop', hash('xxh128', $obligation));
                }
            }
        }
        if ($transfer !== null) {
            $transfer['revision'] = $session->revision();
            $this->store->saveTransfer($transfer);
        }
        return true;
    }

    /**
     * A failed transfer leaves the session with the runner it had. A runner whose incarnation is
     * retired and whose own last report is a stop is gone and silent, so the session is released
     * from it instead of being handed back to it.
     */
    private function fallBackToRunner(ListeningSession $session): void
    {
        $runnerId = $session->activeIncarnationId()?->toString();
        $runner = $runnerId === null ? null : $this->store->endpoint($session->getUserId()->toString(), $runnerId);
        if ($runner !== null && $this->goneAndStopped($runner)) {
            $session->releaseSilentRunner();
            return;
        }
        $session->restoreSelection($runner === null ? null : Uuid::fromString($runner['destination_id']));
    }

    /**
     * Whether an incarnation's registration was ended and its own last report is a stop. Nothing shown
     * to it since that report can have started it: a start it was shown and did not answer marks it unknown.
     *
     * @param array<string,mixed> $endpoint
     */
    private function goneAndStopped(array $endpoint): bool
    {
        return ($endpoint['retired_at'] ?? null) !== null && ($endpoint['observed_state'] ?? null) === 'stopped';
    }

    /**
     * The earlier incarnations of the tab that just registered which the session still names, as the
     * target or the source of its open transfer or as its runner, in that order, and which registered
     * with a page identity. One that registered without names no page, and that is never proof.
     *
     * @param array<string,mixed>|null $transfer
     * @param array<string,mixed> $registration
     * @return list<array<string,mixed>>
     */
    private function earlierPagesOfTab(ListeningSession $session, ?array $transfer, array $registration): array
    {
        $owner = $session->getUserId()->toString();
        $endpoints = array_map(fn(string $incarnationId): array => $this->store->endpoint($owner, $incarnationId), $this->namedIncarnations($session, $transfer));
        return array_values(array_filter(
            $endpoints,
            static fn(array $endpoint): bool => $endpoint['public_id'] === $registration['destinationId'] && $endpoint['page_id'] !== null,
        ));
    }

    private function expireControl(ListeningSession $session): void
    {
        $command = $this->store->pendingControl($session->getId()->toString());
        if ($command === null || new DateTimeImmutable($command['expires_at']) > new DateTimeImmutable()) {
            return;
        }
        if (in_array($command['type'], ['volume', 'queue', 'rate'], true)) {
            // None of them can start or stop playback, so the session keeps what it wants and owes no stop.
            // One that never left the server is settled as such; one the runner was shown stays a
            // command the runner may have applied.
            $session->advanceRevision();
            if ($this->neverEffective($session, $command, restoresConfirmedState: false)) {
                $this->store->settleNeverEffective($command['attempt_id'], $session->revision());
            } else {
                $this->store->cancelCommands($command['attempt_id']);
            }
            return;
        }
        if ($this->neverEffective($session, $command, restoresConfirmedState: true)) {
            // The runner was confirmed idle and cannot have been started by this command, so nothing
            // is uncertain: the session wants the confirmed state again and no stop is owed.
            $session->settleUnansweredControl();
            $this->store->settleNeverEffective($command['attempt_id'], $session->revision());
            return;
        }
        $this->store->cancelCommands($command['attempt_id']);
        if ($command['disclosed_at'] !== null && in_array($command['type'], self::STARTING_CONTROLS, true)) {
            // The runner was shown a control that can start playback and did not answer. Its own last
            // report no longer describes it, so neither the stop issued below nor any later stop can
            // settle as harmless before the runner answers.
            $this->store->markRunnerUnknown($command['incarnation_id']);
        }
        $preservePaused = $command['type'] === 'stop' && $session->desiredState() === PlaybackState::Paused;
        $session->retainUncertainRunner();
        if ($preservePaused) {
            $session->advanceRevision();
        } else {
            $session->control(action: 'stop', media: null, queue: null, index: null, position: null, desired: null);
        }
        $this->enqueue(
            $session,
            $command['attempt_id'],
            $command['request_id'],
            $command['incarnation_id'],
            'stop',
            $command['request_digest'],
        );
    }

    /**
     * A stop replaces a control its runner has not answered. A control that cannot have changed the
     * runner settles as never effective and leaves no trace on what is known about the runner. One
     * the runner was shown and that can start playback may have run: the runner turns unknown, so the
     * stop that follows cannot later pass as one that changed nothing.
     *
     * @param array<string,mixed> $command
     */
    private function supersedeControl(ListeningSession $session, array $command): void
    {
        if ($this->neverEffective($session, $command, restoresConfirmedState: false)) {
            $this->store->settleNeverEffective($command['attempt_id'], $session->revision());
            return;
        }
        $this->store->cancelCommands($command['attempt_id']);
        if ($command['disclosed_at'] !== null && in_array($command['type'], self::STARTING_CONTROLS, true)) {
            $session->retainUncertainRunner();
            $this->store->markRunnerUnknown($command['incarnation_id']);
        }
    }

    /**
     * An unanswered control changed nothing on a browser, TV or mobile runner in two cases. It never left
     * the server; or it is a stop or a pause, which can only silence, and the runner was confirmed
     * idle by the session and by its own last report. When settling the control returns the session
     * to its confirmed state, the runner must be confirmed idle in the first case too. A replaced
     * control and an expired volume or queue edit return the session to nothing, so for them never
     * having left the server is enough. A registration that lapsed is no part of this proof: a
     * runner that was shown a play and then cut off keeps playing.
     *
     * @param array<string,mixed> $command
     */
    private function neverEffective(ListeningSession $session, array $command, bool $restoresConfirmedState): bool
    {
        $neverShown = $command['disclosed_at'] === null;
        $idle = in_array($session->observedState(), [ObservedPlaybackState::Stopped, ObservedPlaybackState::Paused], true);
        $provenByAbsence = $neverShown && !$restoresConfirmedState;
        if (!$provenByAbsence && (!$idle || (!$neverShown && !in_array($command['type'], ['stop', 'pause'], true)))) {
            return false;
        }
        $runner = $this->store->endpoint($session->getUserId()->toString(), $command['incarnation_id']);
        return $this->answersForItsPlayer($runner)
            && ($provenByAbsence || in_array($runner['observed_state'], ['stopped', 'paused'], true));
    }

    /**
     * A confirmed paused or stopped browser, TV or mobile runner keeps its place only while it stays
     * registered. Once it has gone, no destination carries it and every client would be refused
     * playback for good, so the session continues at its cursor without an executor. The store holds
     * the proof; a session whose state is unknown, or that has a transfer or a command outstanding,
     * releases nothing.
     *
     * @param array<string,mixed>|null $transfer
     */
    private function releaseGoneRunner(ListeningSession $session, ?array $transfer): void
    {
        if ($transfer !== null || $session->activeIncarnationId() === null) {
            return;
        }
        if ($session->desiredState() === PlaybackState::Paused
            && $session->observedState() === ObservedPlaybackState::Paused
            && $this->store->retireConfirmedPausedBrowser($session)) {
            $session->releaseConfirmedPausedRunner();
        } elseif ($session->desiredState() === PlaybackState::Stopped
            && $session->observedState() === ObservedPlaybackState::Stopped
            && $this->store->retireConfirmedStoppedBrowser($session)) {
            $session->releaseConfirmedStoppedRunner();
        }
    }

    /**
     * Ends the hold of a browser, TV or mobile destination that is no longer registered, on the listener's
     * word alone: the session's runner when no transfer is open, or the target of an uncertain
     * transfer. Nothing proves that destination silent, so the guard is the one fact the server has:
     * while the destination still reports, the server can reach it and cannot tell a crashed tab from
     * a playing one. A runner that a proof releases in this same request was held when the request
     * arrived and counts as overridden. Each overridden incarnation is retired, so a late report
     * cannot make it available again, and keeps what it last reported and its capability.
     *
     * @param array<string,mixed>|null $transfer
     * @return string The incarnation the override is recorded against.
     */
    private function override(ListeningSession $session, ?array $transfer): string
    {
        $owner = $session->getUserId()->toString();
        $held = $session->activeIncarnationId()?->toString();
        $this->releaseGoneRunner($session, $transfer);
        if ($held !== null && $session->activeIncarnationId() === null) {
            return $held;
        }
        if ($transfer !== null && $transfer['state'] !== 'uncertain') {
            throw new ConflictException('Playback controls wait for transfer reconciliation.');
        }
        $destinationId = $transfer['target_incarnation_id'] ?? $held;
        $destination = $destinationId === null ? null : $this->store->endpoint($owner, $destinationId);
        if ($destination === null || !$this->answersForItsPlayer($destination)) {
            throw new ConflictException('No playback is waiting to be overridden.');
        }
        if ($destination['available']) {
            throw new ConflictException('The destination is still connected. Stop playback there.');
        }
        $this->releaseAndRetire($session, $destinationId, $transfer, stopped: false);
        // The failed transfer falls back to its source. A source that is no longer registered either
        // holds the session just as its target did, so the same request ends its hold too.
        $sourceId = $transfer['source_incarnation_id'] ?? null;
        if ($sourceId !== null && $session->activeIncarnationId()?->toString() === $sourceId) {
            $source = $this->store->endpoint($owner, $sourceId);
            if ($this->answersForItsPlayer($source) && !$source['available']) {
                $this->releaseAndRetire($session, $sourceId, $this->openTransfer($session), stopped: false);
            }
        }
        return $destinationId;
    }

    /**
     * Releases the session from an incarnation that will not answer again and ends its registration.
     * One retired as stopped is recorded silent; otherwise it keeps what it last reported.
     *
     * @param array<string,mixed>|null $transfer The session's open transfer as it stands now.
     */
    private function releaseAndRetire(ListeningSession $session, string $incarnation, ?array $transfer, bool $stopped): void
    {
        $this->releaseIncarnation($session, $incarnation, null, $transfer);
        $this->store->retireIncarnation($incarnation, stopped: $stopped);
    }

    /** @return array<string,mixed>|null */
    private function openTransfer(ListeningSession $session): ?array
    {
        return $this->store->currentTransfer($session->getId()->toString());
    }

    /** @param array<string,mixed> $endpoint */
    private function answersForItsPlayer(array $endpoint): bool
    {
        return in_array($endpoint['kind'], PlaybackDestinationKind::ANSWERS_FOR_ITS_PLAYER, true);
    }

    /**
     * Whether the transfer's step ran out of time, or the destination that its step waits for is no longer
     * registered: the target while it prepares, or the source while it is asked to quiesce. A preparation
     * may run far longer than any other step. A source that gives no sign of life may still be playing,
     * which the listener has to hear soon. An endpoint whose own request this is has not gone: its late
     * answer counts for as long as the step has time and nobody else has ended the transfer.
     *
     * @param array<string,mixed> $transfer
     * @param array<string,mixed>|null $asking The endpoint that the request comes from.
     */
    private function cannotFinish(array $transfer, ?array $asking): bool
    {
        $present = ($asking['retired_at'] ?? null) === null ? $asking['id'] ?? null : null;
        $isGone = static fn(string $end): bool => !$transfer["{$end}_available"] && $transfer["{$end}_incarnation_id"] !== $present;

        return new DateTimeImmutable($transfer['expires_at']) <= new DateTimeImmutable()
            || ($transfer['state'] === 'preparing' && $isGone('target'))
            || ($transfer['state'] === 'quiescing' && $isGone('source'));
    }

    /**
     * A transfer that ran out of time fails when its target was never shown a start: nothing new can be
     * playing. Once the target was shown its start it may be playing, and the transfer stays uncertain
     * until the target confirms a stop.
     *
     * @param array<string,mixed> $transfer
     */
    private function expireTransfer(ListeningSession $session, array $transfer): void
    {
        $model = $this->model($transfer);
        $quiescing = $model->state() === 'quiescing';
        $model->expire($this->store->attemptDisclosed($transfer['id'], 'start'));
        $this->store->cancelCommands($transfer['id']);
        $session->advanceRevision();
        $this->persistTransfer($session, $transfer, $model);
        if ($model->state() === 'uncertain') {
            $session->retainUncertainRunner();
            return;
        }
        $this->fallBackToRunner($session);
        if ($quiescing
            && !in_array($session->observedState(), [ObservedPlaybackState::Stopped, ObservedPlaybackState::Paused], true)
            && $this->store->attemptDisclosed($transfer['id'], 'quiesce')) {
            // The source was shown the quiesce and did not answer: it may have paused or may still play.
            $session->retainUncertainRunner();
        }
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $endpoint
     * @param array<string,mixed>|null $transfer
     */
    private function acknowledge(ListeningSession $session, array $input, array $endpoint, ?array $transfer): void
    {
        $command = $this->store->command($session->getUserId()->toString(), $this->uuid($input, 'commandId'));
        if ($command['incarnation_id'] !== $endpoint['id'] || $command['attempt_id'] !== $this->uuid($input, 'attemptId')
            || (int) $command['epoch'] !== ($input['epoch'] ?? null) || (int) $command['revision'] !== ($input['revision'] ?? null)) {
            throw new ConflictException('Stale command acknowledgement.');
        }
        $outcome = $input['outcome'] ?? null;
        if (!is_string($outcome)) {
            throw new InvalidArgumentException('Acknowledgement outcome is required.');
        }
        $rejectionReason = $input['rejectionReason'] ?? null;
        if ($rejectionReason !== null && ($outcome !== 'rejected' || !in_array($rejectionReason, PlaybackRejectionReason::VALUES, true))) {
            throw new InvalidArgumentException('Invalid playback rejection reason.');
        }
        if ($command['acknowledged_at'] !== null) {
            if ($command['outcome'] !== $outcome || ($command['rejection_reason'] ?? null) !== $rejectionReason) {
                throw new ConflictException('Command outcome has already been recorded.');
            }
            return;
        }
        if ((int) $session->revision() !== (int) $command['revision']) {
            throw new ConflictException('The session revision has advanced.');
        }
        if ($transfer !== null && $transfer['id'] === $command['attempt_id']) {
            $model = $this->model($transfer);
            if ($model->command() !== $command['type'] || $model->commandEndpoint() !== $endpoint['id']) {
                throw new ConflictException('Transfer command has been superseded.');
            }
            $model->acknowledge($outcome, isset($input['position']) ? $this->position($input) : null);
            $session->advanceRevision();
            if ($outcome === 'quiesced') {
                $session->confirmQuiescence($model->position());
            }
            $title = $this->store->transferredTitle($transfer['session_id'], $transfer['request_id']);
            if ($model->state() === 'committed') {
                $target = $this->store->endpoint($session->getUserId()->toString(), $transfer['target_incarnation_id']);
                $position = $model->position();
                if ($title !== null) {
                    $position = (float) $title['position'];
                    $session->takeTitle(PlaybackMedia::fromArray($title['media']), $title['queue'], $title['currentTrackIndex'], (float) ($title['rate'] ?? PlaybackRate::NORMAL));
                }
                $session->commitDestination(Uuid::fromString($transfer['target_incarnation_id']), Uuid::fromString($target['destination_id']), PlaybackState::from($transfer['desired_state']), $position);
                $this->store->observe($target['id'], $transfer['desired_state'], $position);
            }
            if ($model->state() === 'uncertain') {
                $session->retainUncertainRunner();
            }
            if ($model->state() === 'failed') {
                $this->fallBackToRunner($session);
            }
            $this->store->acknowledgeCommand($command['id'], $outcome, $rejectionReason);
            $this->persistTransfer($session, $transfer, $model, $title);
            return;
        }
        if ($command['type'] === 'advance') {
            $advance = $this->episodeAdvance ?? throw new ConflictException('Episode advance is unavailable.');
            $advance->acknowledge(
                $session,
                $command,
                $outcome,
                $outcome === 'applied' ? $this->position($input) : null,
                $endpoint['id'],
                $transfer !== null,
                $rejectionReason,
            );
            return;
        }
        $expected = match ($command['type']) {
            'play' => 'playing','pause' => 'paused','stop' => 'stopped','seek','load','volume','queue','subtitle','rate' => 'applied', default => null,
        };
        if ($outcome !== $expected && $outcome !== 'rejected') {
            throw new ConflictException('Unexpected command acknowledgement.');
        }
        if ($command['type'] === 'volume') {
            if ($outcome === 'applied') {
                $this->store->observeVolume($endpoint['id'], $this->volume($input));
            }
            $this->store->acknowledgeCommand($command['id'], $outcome, $rejectionReason);
            $session->advanceRevision();
            return;
        }
        if ($command['type'] === 'rate' && $outcome === 'applied') {
            $session->changeRate(PlaybackRate::fromInput($input['rate'] ?? null));
        }
        if ($command['type'] === 'queue' || $command['type'] === 'rate') {
            // Neither a queue edit nor a change of the rate can start, stop or move playback, so its
            // answer says nothing about playback, applied or rejected: what the session and the
            // runner last knew stands. The answer records the cursor and renews the runner's presence.
            $cursor = isset($input['position']) ? $this->position($input) : $session->getPosition();
            $this->store->acknowledgeCommand($command['id'], $outcome, $rejectionReason);
            $session->observePlayback($session->observedState(), $cursor);
            $this->store->reportCursor($endpoint['id'], $cursor);
            $session->advanceRevision();
            return;
        }
        $this->store->acknowledgeCommand($command['id'], $outcome, $rejectionReason);
        if ($command['type'] === 'stop' && $outcome === 'rejected' && $session->desiredState() === PlaybackState::Paused) {
            $session->retainUncertainRunner();
            $session->advanceRevision();
            $this->enqueue($session, $command['attempt_id'], $command['request_id'], $endpoint['id'], 'stop', $command['request_digest']);
            return;
        }
        $session->confirmControl($outcome === 'rejected', $command['type'] !== 'stop' && isset($input['position']) ? $this->position($input) : null);
        $this->store->observe($endpoint['id'], $command['type'] === 'stop' && $outcome === 'stopped' ? 'stopped' : $session->observedState()->value, $session->getPosition());
        $session->advanceRevision();
    }

    /**
     * @param array<string,mixed> $transfer
     * @param array<string,mixed>|null $title What the target starts instead of what the session holds.
     */
    private function persistTransfer(ListeningSession $session, array $transfer, PlaybackTransfer $model, ?array $title = null): void
    {
        $position = (float) ($title['position'] ?? $model->position());
        $transfer['state'] = $model->state();
        $transfer['position'] = $position;
        $transfer['revision'] = $session->revision();
        $this->store->saveTransfer($transfer);
        if ($model->command() !== null) {
            $payload = match (true) {
                $title === null => ['position' => $position, 'desiredState' => $model->desiredState],
                // The source answers for what it plays itself, and only the target learns of the title.
                $model->command() === 'quiesce' => [],
                default => $title,
            };
            $this->enqueue($session, $transfer['id'], $transfer['request_id'], $model->commandEndpoint(), $model->command(), $transfer['request_digest'], null, $payload);
        }
    }

    /** @param array<string,mixed> $extra */
    private function enqueue(ListeningSession $session, string $attemptId, string $requestId, ?string $incarnationId, string $type, string $requestDigest, ?string $id = null, array $extra = []): void
    {
        $endpoint = $incarnationId === null ? null : $this->store->endpoint($session->getUserId()->toString(), $incarnationId);
        $this->store->insertCommand(['id' => $id ?? (new Uuid())->toString(), 'session_id' => $session->getId()->toString(), 'user_id' => $session->getUserId()->toString(),
            'attempt_id' => $attemptId, 'request_id' => $requestId, 'request_digest' => $requestDigest, 'incarnation_id' => $incarnationId, 'epoch' => $endpoint === null ? null : (int) $endpoint['epoch'],
            'revision' => $session->revision(), 'type' => $type,
            'payload' => $extra + self::contents($session) + [
                'subtitleRendererSupported' => $endpoint !== null && in_array('subtitle-rendering', $endpoint['capabilities'] ?? [], true)]]);
    }

    /** @param array<string,mixed> $transfer */
    private function model(array $transfer): PlaybackTransfer
    {
        return new PlaybackTransfer($transfer['id'], $transfer['source_incarnation_id'], $transfer['target_incarnation_id'], $transfer['desired_state'], (float) $transfer['position'], $transfer['state']);
    }

    /** @param array<string,mixed> $input
     * @param array<string,string> $refusalDetails
     */
    private function expectRevision(ListeningSession $session, array $input, array $refusalDetails = []): void
    {
        if (!isset($input['expectedRevision']) || !is_int($input['expectedRevision']) || $input['expectedRevision'] !== (int) $session->revision()) {
            throw new ConflictException('Playback revision conflict.', $refusalDetails);
        }
    }

    private function subtitleMedia(Uuid $owner, PlaybackMedia $media): PlaybackMedia
    {
        if ($media->selectedSubtitleKey === null) {
            return $media;
        }
        if ($media->kind !== 'video') {
            throw new InvalidArgumentException('Only video playback may select subtitles.');
        }
        $this->mediaAccess->assertVideoAccess($owner, $media->publicId);
        if ($media->selectedSubtitleKey === 'off') {
            return $media;
        }
        $scope = $this->scopes?->forUser($owner)->getLibraries();
        $asset = $scope === null ? null : $this->subtitles?->resolve($media->publicId, $scope, $media->selectedSubtitleKey);
        if ($asset === null || $asset->sourceKind === 'font') {
            throw new ConflictException('The selected subtitle is unavailable.');
        }
        if ($media->selectedSubtitleRevision !== null && $media->selectedSubtitleRevision !== $asset->revision) {
            throw new ConflictException('The selected subtitle source changed.');
        }
        return new PlaybackMedia(
            $media->kind,
            $media->publicId,
            $media->viewing,
            $media->selectedSubtitleKey,
            $asset->revision,
            $media->subtitleOffsetMs,
        );
    }

    /** @param list<string> $previousQueue Whose songs were checked when they came. */
    private function assertQueuePlayable(Uuid $owner, ListeningSession $session, array $previousQueue): void
    {
        if ($session->getQueue() === $previousQueue) {
            return;
        }
        $this->mediaAccess->assertTracksAccess($owner, array_map(PublicId::fromString(...), $session->getQueue()));
    }

    /**
     * The session as it will be once the target of a transfer has started the title that the request
     * brings, or null for a transfer of what the session holds. The rules of a load decide whether it
     * can be. The session itself keeps what it holds until then, so a refused transfer leaves nothing
     * to restore, and its source goes on answering for its own title.
     *
     * @param array<string,mixed> $input
     */
    private function startedTitle(Uuid $userId, ListeningSession $session, array $input): ?ListeningSession
    {
        $media = PlaybackMedia::fromInput($input['media'] ?? null);
        if ($media === null) {
            if (array_any(['queue', 'currentTrackIndex', 'position', 'desiredState', 'rate'], static fn(string $field): bool => isset($input[$field]))) {
                throw new InvalidArgumentException('A transfer takes a queue, a position, a state or a rate only together with media.');
            }
            return null;
        }
        $desired = PlaybackState::tryFrom($input['desiredState'] ?? 'playing');
        if ($desired === null || $desired === PlaybackState::Stopped) {
            throw new InvalidArgumentException('A transfer starts its media playing or paused.');
        }
        $started = ListeningSession::reconstitute(clone $session->getState());
        $started->control(
            'load',
            $this->subtitleMedia($userId, $media),
            $input['queue'] ?? null,
            $input['currentTrackIndex'] ?? null,
            isset($input['position']) ? $this->position($input) : null,
            $desired,
            rate: isset($input['rate']) ? PlaybackRate::fromInput($input['rate']) : null,
        );
        $this->assertQueuePlayable($userId, $started, $session->getQueue());
        return $started;
    }

    /** @return array{media:?array<string,mixed>,queue:array<array-key,mixed>,currentTrackIndex:int,position:float,rate:float,desiredState:string} What a command says about the session. */
    private static function contents(ListeningSession $session): array
    {
        return ['media' => $session->media()?->toArray(), 'queue' => $session->getQueue(), 'currentTrackIndex' => $session->getCurrentTrackIndex(),
            'position' => $session->getPosition(), 'rate' => $session->rate(), 'desiredState' => $session->desiredState()->value];
    }

    /** @param array<string,mixed> $input */
    private function replayRequest(ListeningSession $session, string $requestId, PlaybackOperation $operation, array $input): bool
    {
        return $this->store->rememberRequest($session->getId()->toString(), $requestId, PlaybackRequestIdentity::digest($operation, $input));
    }

    /**
     * The page identity a registration names, or null when it names none.
     *
     * @param array<string,mixed> $input
     */
    private function pageIdentity(array $input): ?string
    {
        $pageId = $input['pageId'] ?? null;
        if ($pageId === null) {
            return null;
        }
        try {
            return strtolower($this->uuid($input, 'pageId'));
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('pageId must be a UUID.');
        }
    }

    /**
     * The cursor an endpoint held when it went away, with the session revision, media and queue position it belongs to.
     *
     * @return array{media:?PlaybackMedia,currentTrackIndex:int,revision:int,position:float}
     */
    private function checkpoint(mixed $checkpoint, string $refusal): array
    {
        if (!is_array($checkpoint) || !array_key_exists('media', $checkpoint)
            || !isset($checkpoint['revision'], $checkpoint['currentTrackIndex'])
            || !is_int($checkpoint['revision']) || $checkpoint['revision'] < 0
            || !is_int($checkpoint['currentTrackIndex']) || $checkpoint['currentTrackIndex'] < 0) {
            throw new InvalidArgumentException($refusal);
        }
        return ['media' => $checkpoint['media'] === null ? null : PlaybackMedia::fromInput($checkpoint['media']),
            'currentTrackIndex' => $checkpoint['currentTrackIndex'], 'revision' => $checkpoint['revision'], 'position' => $this->position($checkpoint)];
    }

    /** @param array<string,mixed> $input */
    private function uuid(array $input, string $key): string
    {
        if (!isset($input[$key]) || !is_string($input[$key])) {
            throw new InvalidArgumentException($key . ' must be a UUID.');
        }
        return Uuid::fromString($input[$key])->toString();
    }

    /** @param array<string,mixed> $input */
    private function position(array $input): float
    {
        $position = $input['position'] ?? null;
        if ((!is_int($position) && !is_float($position)) || !is_finite((float) $position) || $position < 0) {
            throw new InvalidArgumentException('Position must be finite and nonnegative.');
        }
        return (float) $position;
    }

    /** @param array<string,mixed> $input */
    private function volume(array $input): float
    {
        $volume = $input['volume'] ?? null;
        if ((!is_int($volume) && !is_float($volume)) || !is_finite((float) $volume) || $volume < 0 || $volume > 1) {
            throw new InvalidArgumentException('Volume must be finite and between zero and one.');
        }
        return (float) $volume;
    }


}
