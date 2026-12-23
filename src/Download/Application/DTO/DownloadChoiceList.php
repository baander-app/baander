<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\DownloadSelection;
use App\Shared\Domain\Model\PublicId;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Every choice a download of one video to one device offers. A null reason marks an available
 * option; any other names why the option is not offered.
 */
#[Exclude]
final readonly class DownloadChoiceList
{
    /**
     * @param list<array{id: string, width: int, height: int, reason: ?DownloadChoiceReason}> $resolutions the
     *        source's own size as `source`, then each ladder tier as its bounding box
     * @param list<array{codec: string, reason: ?DownloadChoiceReason, rateModes: array<string, ?DownloadChoiceReason>, hdr: array{reason: ?DownloadChoiceReason, rateModes: array<string, ?DownloadChoiceReason>}}> $codecs
     *        each codec in SDR with its rate modes, and with the HDR kept
     * @param list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool, action: 'copy'|'convert'}> $audioTracks
     *        what a converted download does with each audio track
     * @param list<array{key: string, codec: string, language: string, title: string, default: bool, forced: bool, sdh: bool, delivery: 'soft'|'burn_in', reason: ?DownloadChoiceReason}> $subtitleTracks
     *        how a converted download carries each subtitle track, and why one travels only burned in
     */
    public function __construct(
        public PublicId $video,
        public ?DownloadChoiceReason $original,
        public array $resolutions,
        public array $codecs,
        public array $audioTracks,
        public array $subtitleTracks,
    ) {
    }

    /**
     * Why the list does not offer the selection, or null when it does. The resolution's reason comes
     * first, then the codec's, then its rate mode's, each with the HDR kept when the selection keeps
     * it.
     *
     * @throws InvalidArgumentException when the selection names a resolution, codec or track the list does not hold, carries an image subtitle as a track, or leaves out the audio of a video that has some
     */
    public function refusalFor(DownloadSelection $selection): ?DownloadChoiceReason
    {
        if ($selection->original) {
            return $this->original;
        }
        $resolution = array_find($this->resolutions, static fn (array $choice): bool => $choice['id'] === $selection->resolution);
        $codec = array_find($this->codecs, static fn (array $choice): bool => $choice['codec'] === $selection->videoCodec);
        $audio = array_column($this->audioTracks, 'streamIndex');
        $subtitles = array_column($this->subtitleTracks, 'delivery', 'key');
        if (
            $resolution === null
            || $codec === null
            || array_diff($selection->audioStreams, $audio) !== []
            || array_diff($selection->subtitles, array_keys($subtitles)) !== []
            || ($selection->burnInSubtitle !== null && !isset($subtitles[$selection->burnInSubtitle]))
        ) {
            throw new InvalidArgumentException('The selection names a resolution, codec, audio track or subtitle track the video does not offer.');
        }
        if (array_any($selection->subtitles, static fn (string $key): bool => $subtitles[$key] !== 'soft')) {
            throw new InvalidArgumentException('An image subtitle is only burned in.');
        }
        if ($selection->audioStreams === [] && $audio !== []) {
            throw new InvalidArgumentException('A converted download of a video with audio carries at least one audio track.');
        }
        $video = $selection->keepHdr ? $codec['hdr'] : $codec;

        return $resolution['reason'] ?? $video['reason'] ?? $video['rateModes'][$selection->rateMode?->value] ?? null;
    }

    /** @return list<int> the streams of the audio tracks a converted download copies */
    public function copiedAudio(): array
    {
        return array_filter($this->audioTracks, static fn (array $track): bool => $track['action'] === 'copy')
            |> (static fn (array $copied): array => array_column($copied, 'streamIndex'));
    }
}
