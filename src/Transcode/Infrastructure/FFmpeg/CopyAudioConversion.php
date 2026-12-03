<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The AAC encode of a copy's audio, for a source whose audio a copy cannot pass into MP4 unchanged,
 * such as a Blu-ray title's AC-3, DTS or TrueHD. It converts the format as an encode does, the
 * surround downmix, channel layout and sample rate of the session's profile, and leaves loudness and
 * dynamics as the source has them, as a copied AAC stream keeps them.
 */
#[Exclude]
final readonly class CopyAudioConversion
{
    public function __construct(
        public AudioProfile $profile,
        public AacImplementation $implementation,
        public string $filters,
    ) {
        if ($profile->codec !== 'aac') {
            throw new InvalidArgumentException('A copy converts its audio to AAC only.');
        }
    }

    public static function of(VideoProbeResult $probe, AudioProfile $profile, ?AacImplementation $implementation): self
    {
        return new self(
            $profile,
            $implementation ?? AacImplementation::Ffmpeg,
            AudioFilterBuilder::create()->downmix($probe, $profile)->channelLayout($profile)->resample($probe, $profile)->build(),
        );
    }
}
