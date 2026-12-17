<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Shared\Domain\Model\PublicId;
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
}
