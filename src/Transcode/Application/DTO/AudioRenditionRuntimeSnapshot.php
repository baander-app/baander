<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Domain\ValueObject\AacImplementation;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AudioRenditionRuntimeSnapshot
{
    public function __construct(
        public string $key,
        public AudioRenditionInput $input,
        public string $state,
        public int $generation,
        public ?string $partialPath,
        public ?string $finalPath,
        public ?string $error,
        public bool $ownershipLive = false,
        /** The AAC implementation a failed encode used; null when it used none or has not failed. */
        public ?AacImplementation $failedAacImplementation = null,
        /** A refusal: the next request for the rendition starts a new attempt. */
        public bool $failureRetryable = false,
        /** It failed within the last minute. */
        public bool $failedLately = false,
    ) {}

    public function generationDirectory(): string
    {
        return $this->directoryOf($this->generation);
    }

    /** The finished file of the attempt that runs, or of the one that the next claim begins. */
    public function expectedPath(): string
    {
        $isUnclaimed = in_array($this->state, ['pending', 'running'], true) && !$this->ownershipLive;

        return $this->directoryOf($isUnclaimed ? $this->generation + 1 : $this->generation) . '/' . $this->input->sourceSignature;
    }

    private function directoryOf(int $generation): string
    {
        return rtrim($this->input->outputDirectory, '/') . '/generation-' . $generation;
    }
}
