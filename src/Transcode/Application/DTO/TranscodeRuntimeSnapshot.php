<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class TranscodeRuntimeSnapshot
{
    public function __construct(
        public Uuid $jobId,
        public Uuid $sessionId,
        public string $requestId,
        public DesiredTranscodeState $desired,
        public int $desiredRevision,
        public int $observedRevision,
        public int $generation,
        public string $outcome,
        public ?string $outputDirectory,
        public ?string $error,
        public bool $ownershipLive = false,
        /** The generation the latest request began; a worker's claim of that request begins a later one. */
        public ?int $requestedGeneration = null,
    ) {}

    /** Whether a client that saw this generation has seen the latest request, claimed or not. */
    public function latestRequestSeenAt(int $generation): bool
    {
        return $generation >= ($this->requestedGeneration ?? $this->generation) && $generation <= $this->generation;
    }
}
