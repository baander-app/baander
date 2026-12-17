<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;
use App\Transcode\Infrastructure\FFmpeg\EncodePresentationIdentity;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\TestCase;

final class EncodePresentationIdentityTest extends TestCase
{
    public function testStableIdentityTracksActualEncodingInputs(): void
    {
        $probe = $this->probe();
        $encoder = $this->encoder();
        $derive = static fn(
            string $hash = 'source',
            ?VideoProbeResult $source = null,
            ?QualityTier $tier = null,
            ?AudioProfile $audio = null,
            array $languages = ['en'],
            ?SegmentEncoder $settings = null,
        ) => EncodePresentationIdentity::derive(
            VideoSourceInput::file('/library/film.mkv'),
            $hash,
            $source ?? $probe,
            $tier ?? QualityTier::p720(),
            $audio ?? AudioProfile::streamingStereo(),
            $languages,
            $settings ?? $encoder,
        );
        $selection = $derive();
        self::assertSame($selection->canonicalKey(), $derive()->canonicalKey());
        self::assertSame(3, $selection->videoStreamIndex);
        self::assertSame(7, $selection->audioStreamIndex);
        foreach ([
            $derive(hash: 'other'),
            $derive(source: $this->probe(8)),
            $derive(tier: QualityTier::p1080()),
            $derive(audio: AudioProfile::mobileMono()),
            $derive(languages: ['fr']),
            $derive(settings: $this->encoder('libx264')),
        ] as $changed) {
            self::assertNotSame($selection->canonicalKey(), $changed->canonicalKey());
        }
    }

    public function testASourceQualityEncodeIsNotTheTierOfTheSameFrame(): void
    {
        $derive = fn(QualityTier $tier): PresentationSelection => EncodePresentationIdentity::derive(
            VideoSourceInput::file('/library/film.mkv'), 'source', $this->probe(), $tier, AudioProfile::streamingStereo(), [], $this->encoder(),
        );
        $source = $derive(QualityTier::source(1920, 1080));

        self::assertSame(
            [...QualityTier::p1080()->jsonSerialize(), 'name' => 'source'],
            QualityTier::source(1920, 1080)->jsonSerialize(),
            'the same frame, bitrates and level as the 1080p tier, so the identity of a full HD source encode stays as it was',
        );
        self::assertNotSame($derive(QualityTier::p1080())->canonicalKey(), $source->canonicalKey());
        self::assertSame($source->canonicalKey(), $derive(QualityTier::named('source', 1920, 1080))->canonicalKey(), 'a job rebuilds the identity it was admitted with');
    }

    public function testOffsetIsAnActualEncodingInputAndSelectedAudioMustExist(): void
    {
        $probe = $this->probe();
        $encoder = $this->encoder();
        $base = EncodePresentationIdentity::derive(
            VideoSourceInput::file('/library/film.mkv'),
            'source',
            $probe,
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
            [],
            $encoder,
        );
        foreach ([-750, 750] as $offset) {
            $selection = EncodePresentationIdentity::derive(
                VideoSourceInput::file('/library/film.mkv'),
                'source',
                $probe,
                QualityTier::p720(),
                AudioProfile::streamingStereo(),
                [],
                $encoder,
                $offset,
            );
            self::assertNotSame($base->encodingFingerprint, $selection->encodingFingerprint);
            self::assertSame($offset, $selection->audioOffsetMs);
        }
        self::assertSame(0, $probe->withSelectedAudioStream(7)->selectedAudioStreamOrdinal());
        $this->expectException(\InvalidArgumentException::class);
        $probe->withSelectedAudioStream(0);
    }

    public function testBurnInIdentitySeparatesOffTracksRevisionsAndIgnoresTemporaryPaths(): void
    {
        $derive = fn(?SubtitleBurnIn $burn = null, ?string $key = null, ?string $revision = null) => EncodePresentationIdentity::derive(
            VideoSourceInput::file('/library/film.mkv'),
            'source', $this->probe(), QualityTier::p720(), AudioProfile::streamingStereo(), [], $this->encoder(),
            subtitleBurnIn: $burn, selectedSubtitleKey: $key, subtitleRevision: $revision,
        );
        $base = $derive(new SubtitleBurnIn('/first/path.ass'), 's2', 'v1');
        self::assertSame($base->canonicalKey(), $derive(new SubtitleBurnIn('/second/path.ass'), 's2', 'v1')->canonicalKey());
        foreach ([$derive(), $derive(new SubtitleBurnIn('/path.ass'), 's3', 'v1'), $derive(new SubtitleBurnIn('/path.ass'), 's2', 'v2')] as $other) {
            self::assertNotSame($base->canonicalKey(), $other->canonicalKey());
        }
        self::assertSame('s2', PresentationSelection::fromArray($base->jsonSerialize())->selectedSubtitleKey);
    }

    public function testOnlyAHardwareEncodeIdentityFollowsTheBitrateMultiplier(): void
    {
        $fingerprint = fn(string $codec, float $multiplier, ?SubtitleBurnIn $burn = null): ?string => EncodePresentationIdentity::derive(
            VideoSourceInput::file('/library/film.mkv'),
            'source', $this->probe(), QualityTier::p1080(), AudioProfile::streamingStereo(), [], $this->encoder($codec, $multiplier),
            subtitleBurnIn: $burn, selectedSubtitleKey: $burn === null ? null : 's2', subtitleRevision: $burn === null ? null : 'v1',
        )->encodingFingerprint;
        $burnIn = new SubtitleBurnIn('/subtitles/en.ass');

        self::assertNotSame($fingerprint('hevc_nvenc', 1.0), $fingerprint('hevc_nvenc', 1.5));
        self::assertSame($fingerprint('libx265', 1.0), $fingerprint('libx265', 1.5));
        self::assertSame($fingerprint('hevc_nvenc', 1.0, $burnIn), $fingerprint('hevc_nvenc', 1.5, $burnIn), 'a burn-in encodes in software at the tier rates');
    }

    public function testUnverifiedStreamIndexCannotQualifyAnArtifact(): void
    {
        $this->expectException(TranscodeStartupUnavailableException::class);
        EncodePresentationIdentity::derive(
            VideoSourceInput::file('/library/film.mkv'),
            'source',
            $this->probe(null),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
            [],
            $this->encoder(),
        );
    }

    private function probe(?int $audioIndex = 7): VideoProbeResult
    {
        return new VideoProbeResult(
            12,
            1920,
            1080,
            24,
            null,
            null,
            'yuv420p',
            5000000,
            'h264',
            2,
            'aac',
            48000,
            false,
            [new AudioStreamInfo('en', 'aac', 2, 48000, 128000, 'English', true, 'stereo', $audioIndex)],
            videoStreamIndex: 3,
        );
    }

    private function encoder(string $codec = 'libx265', float $bitrateMultiplier = 1.0): SegmentEncoder
    {
        return new SegmentEncoder(
            new MediaExecutionPolicy(new DeploymentProfile()),
            EncoderProfile::fromEncoderName($codec),
            $bitrateMultiplier,
        );
    }
}
