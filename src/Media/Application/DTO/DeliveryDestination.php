<?php

declare(strict_types=1);

namespace App\Media\Application\DTO;

use App\Transcode\Application\DTO\RequestedQuality;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class DeliveryDestination
{
    public ?string $qualityTier;

    /**
     * @param list<string> $containers
     * @param list<string> $videoCodecs
     * @param list<string> $audioCodecs
     * @param list<string> $transports
     * @param list<string> $pixelFormats
     * @param list<string> $passthroughAudioCodecs
     */
    public function __construct(
        public array $containers,
        public array $videoCodecs = [],
        public array $audioCodecs = [],
        public ?int $maxWidth = null,
        public ?int $maxHeight = null,
        public ?int $maxAudioChannels = null,
        public ?int $audioStreamIndex = null,
        public bool $subtitleBurnIn = false,
        public array $transports = ['file'],
        public int $maxBitDepth = 8,
        public bool $supportsHdr = false,
        public array $pixelFormats = ['yuv420p', 'yuvj420p', 'nv12'],
        public bool $sourcePlaybackFailed = false,
        public int $audioOffsetMs = 0,
        ?string $qualityTier = null,
        public ?string $selectedSubtitleKey = null,
        public bool $subtitleRendererSupported = true,
        public int $subtitleOffsetMs = 0,
        public ?string $selectedSubtitleRevision = null,
        /** The destination plays the selected audio track from inside the original file. */
        public bool $selectsTracksInFile = false,
        /** The audio codecs the destination passes to its output undecoded. */
        public array $passthroughAudioCodecs = [],
        /** The destination finds a place in any MP3 file, also without a table of its frames, because it reads the file up to there. */
        public bool $findsPlacesInMp3 = false,
    ) {
        if ($selectedSubtitleRevision !== null && ($selectedSubtitleRevision === '' || strlen($selectedSubtitleRevision) > 128)) {
            throw new \InvalidArgumentException('Invalid selected subtitle revision.');
        }
        if ($selectedSubtitleKey !== null && preg_match('/^(?:s[0-9]+|x[a-f0-9]+)$/D', $selectedSubtitleKey) !== 1) {
            throw new \InvalidArgumentException('Invalid selected subtitle key.');
        }
        $this->qualityTier = $qualityTier === null ? null : RequestedQuality::fromString($qualityTier)->id;

        if ($subtitleOffsetMs < -10000 || $subtitleOffsetMs > 10000) {
            throw new \InvalidArgumentException('Invalid subtitle offset.');
        }
        if ($audioOffsetMs < -10000 || $audioOffsetMs > 10000) {
            throw new \InvalidArgumentException('Audio offset must be between -10000 and 10000 milliseconds.');
        }
        if (
            $transports === []
            || array_diff($transports, ['file', 'hls', 'dash']) !== []
            || $maxBitDepth < 8
            || $maxBitDepth > 16
        ) {
            throw new \InvalidArgumentException('Invalid destination transport or bit depth.');
        }
        if (
            $containers === [] || count($containers) > 32 || count($videoCodecs) > 32 || count($audioCodecs) > 32
            || count($passthroughAudioCodecs) > 32
        ) {
            throw new \InvalidArgumentException('Destination must specify bounded media capabilities.');
        }
        foreach ([...$containers, ...$videoCodecs, ...$audioCodecs, ...$pixelFormats, ...$passthroughAudioCodecs] as $value) {
            if (!self::validCapability($value)) {
                throw new \InvalidArgumentException('Media capabilities must use canonical lowercase codec and container names.');
            }
        }
        foreach ([$maxWidth, $maxHeight, $maxAudioChannels] as $limit) {
            if ($limit !== null && $limit < 1) {
                throw new \InvalidArgumentException('Media limits must be positive.');
            }
        }
        if ($audioStreamIndex !== null && $audioStreamIndex < 0) {
            throw new \InvalidArgumentException('Stream index cannot be negative.');
        }
    }

    public function withSubtitleBurnIn(bool $burnIn): self
    {
        return clone($this, ['subtitleBurnIn' => $burnIn]);
    }

    public function withQualityTier(?string $qualityTier): self
    {
        return clone($this, ['qualityTier' => $qualityTier === null ? null : RequestedQuality::fromString($qualityTier)->id]);
    }

    private static function validCapability(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $value) === 1;
    }
}
