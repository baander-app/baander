<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

final readonly class HardwareTranscodeDiagnosticsReport
{
    /**
     * @param string $maxEncodeFrame The largest frame the hardware encoder encoded at worker start, or why none was measured.
     * @param string $largestTier The tallest ladder tier whose frame the encoder takes.
     * @param array<string, string> $sourceDecoders Source codec to resolved decoder.
     * @param array<string, string> $sampleCommands Quality tier to sample command.
     * @param list<array{string, string, string, string, string, string}> $acceleratorReference
     * @param list<array{string, string, string, string}> $aacImplementations Setting value, FFmpeg codec name, encoder and decoder availability.
     */
    public function __construct(
        public string $workerIdentity,
        public int $observedAt,
        public string $accelerator,
        public string $encoder,
        public string $decoder,
        public string $hwaccelMethod,
        public string $hwaccelDevice,
        public string $hwaccelOutputFormat,
        public bool $isHardware,
        public float $bitrateMultiplier,
        public string $maxEncodeFrame,
        public string $largestTier,
        public string $hwaccelFlags,
        public string $decoderFlags,
        public array $sourceDecoders,
        public array $sampleCommands,
        public array $acceleratorReference,
        public array $aacImplementations = [],
    ) {
    }
}
