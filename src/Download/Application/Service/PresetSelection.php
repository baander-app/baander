<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\PresetChoices;
use App\Shared\Domain\ValueObject\SubtitleLanguage;
use App\Transcode\Application\DTO\RequestedQuality;
use InvalidArgumentException;

/**
 * Turns a preset's choices into the selection a download of one video to the device starts with,
 * against the choices the video offers the device now.
 *
 * The preset's resolution is a ceiling. A source whose frame's reference tier is at or below it
 * keeps its own frame, named by the ladder tier of that frame when one has it. A larger source
 * takes the ceiling's tier. A resolution refused for being above the source or above the member's
 * cap gives way to the next tier down; any other refusal is the answer, as is a refusal of the
 * codec, its rate mode or its HDR.
 *
 * Each preferred audio language takes the item's track in it, its default track first, in the
 * preset's order; an item with none of them takes its default track, or its first, and an item
 * without audio none. The preferred subtitle language takes one track, burned in or as a soft track,
 * which an image track cannot be; an item with none in it gets no subtitles. A preset that keeps HDR
 * makes an SDR download of an SDR source.
 */
final readonly class PresetSelection
{
    private const array CLAMPED = [DownloadChoiceReason::AboveSource, DownloadChoiceReason::UserCap];

    /** @throws InvalidArgumentException when the choices do not list the preset's codec */
    public function resolve(PresetChoices $preset, DownloadChoiceList $choices): DownloadSelection|DownloadChoiceReason
    {
        $resolution = $this->resolution($preset->resolution, $choices->resolutions);
        if ($resolution instanceof DownloadChoiceReason) {
            return $resolution;
        }
        $subtitle = $this->subtitle($preset, $choices->subtitleTracks);
        $selection = DownloadSelection::converted(
            $resolution,
            $preset->videoCodec,
            $preset->rateMode,
            $preset->rateValue,
            $this->audioStreams($preset->audioLanguages, $choices->audioTracks),
            $subtitle === null || $preset->burnInSubtitles ? [] : [$subtitle],
            $preset->burnInSubtitles ? $subtitle : null,
            $preset->keepHdr && $this->sourceHasHdr($preset->videoCodec, $choices),
        );

        return $choices->refusalFor($selection) ?? $selection;
    }

    /** @param list<array{id: string, width: int, height: int, reason: ?DownloadChoiceReason}> $resolutions */
    private function resolution(string $ceiling, array $resolutions): string|DownloadChoiceReason
    {
        $offered = array_column($resolutions, null, 'id');
        $tiers = array_reverse(RequestedQuality::TIERS);
        $candidates = $ceiling === RequestedQuality::SOURCE
            ? [RequestedQuality::SOURCE, ...$tiers]
            : [$this->atCeiling($ceiling, $offered), ...array_slice($tiers, (int) array_search($ceiling, $tiers, true))];
        $clamped = null;
        foreach (array_unique($candidates) as $id) {
            if (!isset($offered[$id])) {
                continue;
            }
            $reason = $offered[$id]['reason'];
            if (!in_array($reason, self::CLAMPED, true)) {
                return $reason ?? $id;
            }
            $clamped ??= $reason;
        }

        return $clamped ?? DownloadChoiceReason::AboveSource;
    }

    /** @param array<string, array{id: string, width: int, height: int, reason: ?DownloadChoiceReason}> $offered */
    private function atCeiling(string $ceiling, array $offered): string
    {
        $source = $offered[RequestedQuality::SOURCE] ?? null;
        if ($source === null) {
            return $ceiling;
        }
        $reference = RequestedQuality::referenceTier($source['width'], $source['height']);
        if (array_search($reference, RequestedQuality::TIERS, true) > array_search($ceiling, RequestedQuality::TIERS, true)) {
            return $ceiling;
        }
        $sameFrame = array_find(
            $offered,
            static fn (array $choice): bool => $choice['id'] !== RequestedQuality::SOURCE
                && $choice['width'] === $source['width']
                && $choice['height'] === $source['height'],
        );

        return $sameFrame['id'] ?? RequestedQuality::SOURCE;
    }

    /**
     * @param list<string> $languages
     * @param list<array{streamIndex: int, language: ?string, default: bool, ...}> $tracks
     * @return list<int>
     */
    private function audioStreams(array $languages, array $tracks): array
    {
        $remaining = $tracks;
        $chosen = [];
        foreach ($languages as $language) {
            $wanted = SubtitleLanguage::normalize($language);
            $inLanguage = static fn (array $track): bool => SubtitleLanguage::normalize($track['language'] ?? '') === $wanted;
            $key = array_find_key($remaining, static fn (array $track): bool => $track['default'] && $inLanguage($track))
                ?? array_find_key($remaining, $inLanguage);
            if ($key !== null) {
                $chosen[] = $remaining[$key]['streamIndex'];
                unset($remaining[$key]);
            }
        }
        if ($chosen !== []) {
            return $chosen;
        }
        $fallback = array_find($tracks, static fn (array $track): bool => $track['default']) ?? $tracks[0] ?? null;

        return $fallback === null ? [] : [$fallback['streamIndex']];
    }

    /**
     * The key of the track in the preset's subtitle language. A forced track or one for the hard of
     * hearing is taken only when there is no plain one, and the default track goes before its equals.
     *
     * @param list<array{key: string, language: string, default: bool, forced: bool, sdh: bool, delivery: 'soft'|'burn_in', ...}> $tracks
     */
    private function subtitle(PresetChoices $preset, array $tracks): ?string
    {
        if ($preset->subtitleLanguage === null) {
            return null;
        }
        $wanted = SubtitleLanguage::normalize($preset->subtitleLanguage);
        $matching = array_filter(
            $tracks,
            static fn (array $track): bool => SubtitleLanguage::normalize($track['language']) === $wanted
                && ($preset->burnInSubtitles || $track['delivery'] === 'soft'),
        );
        $rank = static fn (array $track): array => [$track['forced'] || $track['sdh'], !$track['default']];
        usort($matching, static fn (array $one, array $other): int => $rank($one) <=> $rank($other));

        return $matching[0]['key'] ?? null;
    }

    private function sourceHasHdr(string $codec, DownloadChoiceList $choices): bool
    {
        $offered = array_find($choices->codecs, static fn (array $choice): bool => $choice['codec'] === $codec);

        return $offered !== null && $offered['hdr']['reason'] !== DownloadChoiceReason::AboveSource;
    }
}
