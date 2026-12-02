<?php

declare(strict_types=1);

namespace App\Media\Application\DTO;

use App\Transcode\Application\DTO\CompletedVideoArtifact;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class DeliveryDecision
{
    public function __construct(
        public DeliveryKind $kind,
        public ?string $reason = null,
        public ?DeliverySelection $selection = null,
        public ?string $url = null,
        public ?string $requestId = null,
        public ?string $jobId = null,
        public ?CompletedVideoArtifact $artifact = null,
        public ?string $sessionId = null,
        public ?string $selectedSubtitleKey = null,
        public string $subtitleDelivery = 'off',
        /** Null where the decision ended before it judged the source quality. */
        public ?bool $sourceQualityAvailable = null,
    ) {}

    public function withSelection(DeliverySelection $selection): self
    {
        return clone($this, ['selection' => $selection]);
    }

    public function withReason(string $reason): self
    {
        return clone($this, ['reason' => $reason]);
    }

    public function withSubtitle(?string $key, string $delivery): self
    {
        return clone($this, ['selectedSubtitleKey' => $key, 'subtitleDelivery' => $delivery]);
    }

    public function withUrl(string $url): self
    {
        return clone($this, ['url' => $url]);
    }

    public function withRequestId(string $requestId): self
    {
        return clone($this, ['requestId' => $requestId]);
    }

    public function withSourceQuality(bool $available): self
    {
        return clone($this, ['sourceQualityAvailable' => $available]);
    }
}
