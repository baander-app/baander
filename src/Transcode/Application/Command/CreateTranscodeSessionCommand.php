<?php

declare(strict_types=1);

namespace App\Transcode\Application\Command;

use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SessionPriority;

final readonly class CreateTranscodeSessionCommand
{
    public string $requestId;

    /**
     * @param string[] $audioLanguages BCP-47 language tags for audio tracks to encode
     */
    public function __construct(
        private Uuid $userId,
        private Uuid $videoId,
        private QualityTier $qualityTier,
        private AudioProfile $audioProfile,
        private SessionPriority $priority = SessionPriority::Normal,
        private array $audioLanguages = [],
        ?string $requestId = null,
        public ?int $audioStreamIndex = null,
        public int $audioOffsetMs = 0,
        /** The presentation selected for this start before it was dispatched; the handler selects it otherwise. */
        public ?PresentationSelection $presentation = null,
        public ?string $selectedSubtitleKey = null,
        public int $subtitleOffsetMs = 0,
        public ?string $selectedSubtitleRevision = null,
        /** False when the caller admits several tiers and waits for all of them together. */
        public bool $awaitAcceptance = true,
        /** The party grant the start plays under; it takes one of the party's transcode slots. */
        public ?PartyPlaybackGrant $party = null,
        /** The cursor the start begins at, in seconds from the beginning of the source. */
        public float $startPosition = 0.0,
        /** Whether the start begins playing or paused at its cursor. */
        public string $startStatus = 'running',
    ) {
        if (!is_finite($startPosition) || $startPosition < 0.0) {
            throw new \InvalidArgumentException('Invalid starting position.');
        }
        if (!in_array($startStatus, ['running', 'paused'], true)) {
            throw new \InvalidArgumentException('Invalid starting playback status.');
        }
        if ($selectedSubtitleRevision !== null && ($selectedSubtitleRevision === '' || strlen($selectedSubtitleRevision) > 128)) {
            throw new \InvalidArgumentException('Invalid selected subtitle revision.');
        }
        if ($subtitleOffsetMs < -10000 || $subtitleOffsetMs > 10000) {
            throw new \InvalidArgumentException('Invalid subtitle offset.');
        }
        if (($audioStreamIndex !== null && $audioStreamIndex < 0) || $audioOffsetMs < -10000 || $audioOffsetMs > 10000) {
            throw new \InvalidArgumentException('Invalid source audio selection.');
        }
        $this->requestId = $requestId ?? Uuid::generate()->toString();
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }
    public function getVideoId(): Uuid
    {
        return $this->videoId;
    }
    public function getQualityTier(): QualityTier
    {
        return $this->qualityTier;
    }
    public function getAudioProfile(): AudioProfile
    {
        return $this->audioProfile;
    }
    public function getPriority(): SessionPriority
    {
        return $this->priority;
    }

    /** @return string[] */
    public function getAudioLanguages(): array
    {
        return $this->audioLanguages;
    }

    public function withPresentation(PresentationSelection $presentation): self
    {
        return clone($this, ['presentation' => $presentation]);
    }
}
