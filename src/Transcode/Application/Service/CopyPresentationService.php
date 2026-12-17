<?php

declare(strict_types=1);

namespace App\Transcode\Application\Service;

use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Transcode\Application\DTO\CopyPresentation;
use App\Transcode\Application\DTO\CopyPresentationInput;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Port\CopyPresentationPortInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\SessionPriority;
use App\Transcode\Domain\ValueObject\SessionState;
use App\Transcode\Domain\ValueObject\TranscodeStatus;

/** A copy holds a video slot, or under remux a shared copy slot, as an encode does, so its start counts toward the user's share. */
final readonly class CopyPresentationService implements CopyPresentationPortInterface
{
    public function __construct(
        private MediaExecutionPolicy $policy,
        private TranscodeJobPortInterface $jobs,
        private TranscodeSessionPortInterface $sessions,
        private TranscodeStoragePortInterface $storage,
        private TranscodeExecutionOwnershipPort $ownership,
        private TransactionPortInterface $transaction,
        private SleeperInterface $sleeper,
        private TranscodeSessionShare $share,
        private SystemSettingsPortInterface $settings,
        private ?PartyTranscodeSlots $partySlots = null,
    ) {
    }

    public function start(CopyPresentationInput $input): CopyPresentation
    {
        if ($input->discTitle?->format === DiscFormat::Dvd) {
            throw new \InvalidArgumentException('A DVD title is always encoded, never copied.');
        }
        $owner = $input->owner;
        $video = $input->video;
        $width = $input->width;
        $height = $input->height;
        $requestId = $input->requestId;
        $selection = new PresentationSelection('copy', $input->sourceHash, $input->videoStreamIndex, $input->audioStreamIndex, $input->container,
            audioPassthrough: $input->audioPassthrough);
        Uuid::fromString($requestId);
        $this->policy->assertAllowed(MediaOperation::VideoStreamCopy);
        $profile = AudioProfile::streamingStereo();
        // Fixed for the session's lifetime as an encode's is; a copy encodes with it only the audio
        // it converts, such as a Blu-ray title's.
        $implementation = AacImplementation::from((string) $this->settings->get(TranscodeSettingDefinitions::AAC_IMPLEMENTATION));
        $party = $input->party;
        $session = $this->transaction->run(function () use ($owner, $video, $selection, $width, $height, $requestId, $profile, $implementation, $party): TranscodeSession {
            // The user's lock comes before any row lock, so one user's copy and encode starts count their sessions in turn.
            $this->share->lock($owner);
            if ($party !== null) {
                $this->partySlots()->admit($owner, $requestId, $party);
            }
            $this->ownership->lockAdmission($video);
            $job = $this->jobs->getOrCreateCopyJob($video, $this->storage->resolveJobDirectory($video, 'copy'), $owner, $selection, $width, $height, $requestId);
            $runtime = $this->ownership->find($job->getId());
            if ($runtime !== null) {
                $this->ownership->lockSession($runtime->sessionId);
                $runtime = $this->ownership->find($job->getId());
            }
            if ($runtime !== null && $runtime->requestId === $requestId && in_array($runtime->outcome, ['pending', 'accepted', 'ready', 'complete'], true)) {
                $existing = $this->sessions->findByUuid($runtime->sessionId);
                // An ended session is not handed back: the share ends a finished copy's session and
                // leaves its execution complete, and its client holds nothing through it.
                if ($existing !== null && $existing->getUserId()->equals($owner)
                    && !in_array($existing->getSessionState(), [SessionState::Cancelled, SessionState::Failed], true)) {
                    if ($party !== null) {
                        $this->partySlots()->record($existing->getId(), $job->getId(), $party);
                    }
                    return $existing;
                }
            }
            $this->share->makeRoom($owner, $video, $requestId);
            if (in_array($job->getStatus(), [TranscodeStatus::Failed, TranscodeStatus::Cancelled], true)) {
                $job->retry();
            }
            $job->attachSession();
            $this->jobs->save($job);
            $session = $this->sessions->createSession($owner, $job->getId(), $video, $profile, SessionPriority::Normal);
            $this->ownership->admit($job->getId(), $session->getId(), $requestId, new DesiredTranscodeState($profile, presentationSelection: $selection, aacImplementation: $implementation));
            if ($party !== null) {
                $this->partySlots()->record($session->getId(), $job->getId(), $party);
            }
            return $session;
        });
        for ($poll = 0; $poll < 50; ++$poll) {
            $runtime = $this->ownership->find($session->getJobId());
            if ($runtime !== null && $runtime->sessionId->equals($session->getId())) {
                if ($runtime->outcome === 'complete' || ($runtime->ownershipLive && in_array($runtime->outcome, ['accepted', 'ready'], true))) {
                    $job = $this->jobs->findByUuid($session->getJobId()) ?? throw new TranscodeStartupUnavailableException();
                    return new CopyPresentation($job->getPublicId(), $session->getPublicId(), $requestId);
                }
                if (in_array($runtime->outcome, ['failed', 'refused', 'cancelled'], true)) {
                    throw new TranscodeStartupUnavailableException();
                }
            }
            $this->sleeper->sleep(0.1);
        }
        $expired = $this->ownership->expireAdmission($session->getJobId(), $session->getId(), $requestId);
        if (!$expired) {
            $runtime = $this->ownership->find($session->getJobId());
            if ($runtime !== null && $runtime->sessionId->equals($session->getId()) && $runtime->requestId === $requestId
                && ($runtime->outcome === 'complete' || ($runtime->ownershipLive && in_array($runtime->outcome, ['accepted', 'ready'], true)))) {
                $job = $this->jobs->findByUuid($session->getJobId()) ?? throw new TranscodeStartupUnavailableException();
                return new CopyPresentation($job->getPublicId(), $session->getPublicId(), $requestId);
            }
        }
        throw new TranscodeStartupUnavailableException();
    }

    /** A copy under a party's grant is never admitted without the party's slot accounting. */
    private function partySlots(): PartyTranscodeSlots
    {
        return $this->partySlots ?? throw new \LogicException('A party start needs the party\'s transcode slots.');
    }
}
