<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;

final class EncodePresentationIdentity
{
    /**
     * The fingerprint hashes the encoder arguments with placeholder paths, so it follows what is
     * encoded, including a disc title's selection, and not where the worker finds the files.
     *
     * @param list<string> $audioLanguages
     */
    public static function derive(
        VideoSourceInput $source,
        string $sourceHash,
        VideoProbeResult $probe,
        QualityTier $tier,
        AudioProfile $audioProfile,
        array $audioLanguages,
        SegmentEncoder $encoder,
        int $audioOffsetMs = 0,
        ?SubtitleBurnIn $subtitleBurnIn = null,
        ?string $selectedSubtitleKey = null,
        ?string $subtitleRevision = null,
    ): PresentationSelection {
        if (($subtitleBurnIn === null) !== ($selectedSubtitleKey === null) || ($selectedSubtitleKey === null) !== ($subtitleRevision === null)) {
            throw new TranscodeStartupUnavailableException();
        }
        $encoder = $encoder->forSource($subtitleBurnIn !== null, $probe->isTurned());
        $audio = $probe->selectedAudioStream();
        if (
            $sourceHash === '' || $probe->videoStreamIndex === null
            || ($probe->hasAudio() && ($audio === null || $audio->streamIndex === null))
        ) {
            throw new TranscodeStartupUnavailableException();
        }
        $arguments = $encoder->buildStreamArgs(
            $source->at('/source'),
            $tier,
            $encoder->buildVideoFilters($probe, $tier),
            '/presentation',
            audioStreamIndex: $probe->selectedAudioStreamOrdinal() ?? 0,
            audioProfile: $audioProfile,
            audioFilters: $encoder->buildAudioFiltersForProfile($probe, $audioProfile),
            hasAudio: $probe->hasAudio(),
            sourceFrameRate: $probe->framerate,
            sourceTimestampOrigin: $probe->sourceTimestampOrigin,
            sourceDuration: $probe->videoEnd ?? 0.0,
            audioOffsetMs: $audioOffsetMs,
            subtitleBurnIn: $subtitleBurnIn === null ? null : new SubtitleBurnIn('/subtitle', $subtitleBurnIn->bitmap, $subtitleBurnIn->streamIndex, $subtitleBurnIn->fontsDirectory === null ? null : '/fonts', $subtitleBurnIn->offsetMs, $subtitleBurnIn->coversFrame),
            sourceFrame: $probe->frame(),
        );
        $fingerprint = json_encode([
            'arguments' => $arguments,
            'audioProfile' => $audioProfile->jsonSerialize(),
            'audioLanguages' => $audioLanguages,
        ], JSON_THROW_ON_ERROR) |> (static fn(string $json): string => hash('xxh128', $json));
        return new PresentationSelection(
            'encode',
            $sourceHash,
            $probe->videoStreamIndex,
            $audio?->streamIndex,
            'mp4',
            $fingerprint,
            $audioOffsetMs,
            $selectedSubtitleKey,
            $subtitleRevision,
            $subtitleBurnIn === null ? 0 : $subtitleBurnIn->offsetMs,
        );
    }
}
