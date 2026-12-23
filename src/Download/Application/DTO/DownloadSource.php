<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Download\Domain\Model\ByteCount;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Transcode\Application\DTO\DownloadAudio;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A video's source as a member's libraries hold it now, and the pin a download of it keeps. */
#[Exclude]
final readonly class DownloadSource
{
    /** The share of an average rate or a target size the encode keeps back for the file's index. */
    private const float KEPT_BACK = 0.01;

    public function __construct(
        public VideoSourceMetadata $metadata,
        public SourcePin $pin,
    ) {
    }

    /**
     * The size a selection's file is computed to have: the source file's for the Original, the
     * average bitrate over the source's duration, or the target size; null for a quality level,
     * whose size its samples measure.
     */
    public function computedBytes(DownloadSelection $selection): ?int
    {
        return match ($selection->original ? null : $selection->rateMode) {
            null => $this->pin->sizeBytes,
            RateMode::Bitrate => ceil((int) $selection->rateValue * $this->duration() / 8) |> ByteCount::saturated(...),
            RateMode::Size => (int) $selection->rateValue,
            RateMode::Quality => null,
        };
    }

    /**
     * Whether an average rate or a target size is more than the selection's audio tracks take: a
     * copied track its own rate, where the probe recorded it, and any other the rate it is converted
     * at. A quality level always is, and so is a target whose source has no known duration.
     */
    public function leavesRoomForVideo(DownloadSelection $selection): bool
    {
        $target = $selection->original ? null : $this->computedBytes($selection);
        if ($target === null || $this->duration() <= 0.0) {
            return true;
        }
        $audio = array_map(fn (int $stream): int => $this->audioBitrate($stream, in_array($stream, $selection->copiedAudioStreams, true)), $selection->audioStreams)
            |> array_sum(...);

        return $target * (1 - self::KEPT_BACK) - $audio * $this->duration() / 8 >= 1.0;
    }

    private function audioBitrate(int $stream, bool $copied): int
    {
        $track = array_find($this->metadata->audioStreams, static fn (array $track): bool => ($track['streamIndex'] ?? null) === $stream);
        $own = $track['bitrate'] ?? null;

        return $copied && is_int($own) && $own > 0 ? $own : DownloadAudio::aacBitrate(is_int($track['channels'] ?? null) ? $track['channels'] : 0);
    }

    private function duration(): float
    {
        return max(0.0, $this->metadata->duration ?? 0.0);
    }
}
