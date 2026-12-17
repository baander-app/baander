<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Capabilities observed by a worker; this is evidence, not a live hardware measurement. The download
 * section is null when the worker published none or it is unreadable; the live fields do not depend
 * on it.
 */
#[Exclude]
final readonly class WorkerEncoderCapabilitiesSnapshot
{
    public function __construct(
        public EncoderProfile $profile,
        public float $bitrateMultiplier,
        public string $workerIdentity,
        public int $observedAt,
        public ?QualifiedDownloadEncoders $download = null,
    ) {
    }
}
