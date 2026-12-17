<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class CompletedVideoArtifact
{
    public function __construct(
        public string $url,
        public string $container,
        public string $videoCodec,
        public ?string $audioCodec,
        public int $width,
        public int $height,
        public ?int $audioChannels,
        public int $sourceVideoStreamIndex,
        public ?int $sourceAudioStreamIndex,
        public int $bitDepth,
        public bool $hdr,
        public string $transport,
        public string $pixelFormat,
        public PublicId $jobId,
        public int $generation,
        public ?string $qualityTier = null,
        public int $audioOffsetMs = 0,
        public bool $sourceCopy = false,
        public ?string $selectedSubtitleKey = null,
        public ?string $subtitleRevision = null,
        public int $subtitleOffsetMs = 0,
        /** A copy that kept its source audio for a destination that passes it through. */
        public bool $audioPassthrough = false,
    ) {}
}
