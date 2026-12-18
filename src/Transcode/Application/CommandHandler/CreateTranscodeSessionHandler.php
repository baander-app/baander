<?php

declare(strict_types=1);

namespace App\Transcode\Application\CommandHandler;

use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Service\PartyTranscodeSlots;
use App\Transcode\Application\Service\TranscodeSessionShare;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\Port\EncodePresentationPort;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\SessionState;
use App\Transcode\Domain\ValueObject\TranscodeStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class CreateTranscodeSessionHandler
{
    public function __construct(
        private MediaExecutionPolicy $executionPolicy,
        private TranscodeJobPortInterface $jobPort,
        private TranscodeSessionPortInterface $sessionPort,
        private TranscodeStoragePortInterface $storagePort,
        private TranscodeExecutionOwnershipPort $ownership,
        private TransactionPortInterface $transaction,
        private TranscodeStartupWait $startupWait,
        private EncodePresentationPort $presentations,
        private SystemSettingsPortInterface $settings,
        private TranscodeSessionShare $share,
        private ?PartyTranscodeSlots $partySlots = null,
    ) {}

    #[AsMessageHandler]
    public function __invoke(CreateTranscodeSessionCommand $command): TranscodeSession
    {
        $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);
        $selection = $command->presentation ?? $this->presentations->select($command);
        $outputDirectory = $this->storagePort->resolveJobDirectory($command->getVideoId(), $command->getQualityTier());
        $session = $this->transaction->run(function () use ($command, $outputDirectory, $selection): TranscodeSession {
            // The user's lock comes before any row lock, so one user's starts count their sessions in turn.
            $this->share->lock($command->getUserId());
            if ($command->party !== null) {
                $this->partySlots()->admit($command->getUserId(), $command->requestId, $command->party);
            }
            $this->ownership->lockAdmission($command->getVideoId());
            $job = $this->jobPort->getOrCreateJob($command->getVideoId(), $command->getQualityTier(), $outputDirectory, $command->getUserId(), $command->getAudioLanguages(), presentationSelection: $selection, requestId: $command->requestId);
            $runtime = $this->ownership->find($job->getId());
            if ($runtime !== null) {
                $this->ownership->lockSession($runtime->sessionId);
                $job = $this->jobPort->findByUuid($job->getId()) ?? $job;
                $runtime = $this->ownership->find($job->getId());
            }
            if ($runtime !== null && $runtime->requestId === $command->requestId && in_array($runtime->outcome, ['pending', 'accepted', 'ready', 'complete'], true)) {
                $existing = $this->sessionPort->findByUuid($runtime->sessionId);
                // A session that was cancelled or has failed is not handed back: its client holds
                // nothing through it, so the start admits a new session over that execution.
                if ($existing !== null && $existing->getUserId()->equals($command->getUserId())
                    && !in_array($existing->getSessionState(), [SessionState::Cancelled, SessionState::Failed], true)) {
                    if ($command->party !== null) {
                        $this->partySlots()->record($existing->getId(), $job->getId(), $command->party);
                    }
                    return $existing;
                }
            }
            $this->share->makeRoom($command->getUserId(), $command->getVideoId(), $command->requestId);
            if (in_array($job->getStatus(), [TranscodeStatus::Failed, TranscodeStatus::Cancelled], true)) {
                $job->retry();
            }
            $job->attachSession();
            $this->jobPort->save($job);
            $session = $this->sessionPort->createSession($command->getUserId(), $job->getId(), $command->getVideoId(), $command->getAudioProfile(), $command->getPriority(), $command->getAudioLanguages());
            // The AAC implementation is fixed for the session's lifetime here, so a
            // seek respawn never changes encoder and a later switch of the setting
            // only affects sessions created after it.
            $implementation = AacImplementation::from((string) $this->settings->get(TranscodeSettingDefinitions::AAC_IMPLEMENTATION));
            $this->ownership->admit($job->getId(), $session->getId(), $command->requestId, new DesiredTranscodeState(
                $command->getAudioProfile(),
                status: $command->startStatus,
                position: $command->startPosition,
                audioLanguages: array_values($command->getAudioLanguages()),
                presentationSelection: $selection,
                aacImplementation: $implementation,
            ));
            if ($command->party !== null) {
                $this->partySlots()->record($session->getId(), $job->getId(), $command->party);
            }
            return $session;
        });

        // The transaction is committed before a worker can accept the execution.
        if ($command->awaitAcceptance) {
            $this->startupWait->await([$session], $command->requestId);
        }

        return $session;
    }

    /** A start under a party's grant is never admitted without the party's slot accounting. */
    private function partySlots(): PartyTranscodeSlots
    {
        return $this->partySlots ?? throw new \LogicException('A party start needs the party\'s transcode slots.');
    }
}
