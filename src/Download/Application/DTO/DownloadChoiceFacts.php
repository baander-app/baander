<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What the download choices for one video and one device are decided from. */
#[Exclude]
final readonly class DownloadChoiceFacts
{
    /**
     * @param ?int $width the source's frame, null when its probe recorded none
     * @param float $sampleAspectRatio the width of a source pixel as it shows, in units of its height
     * @param ?float $duration the source's length in seconds, null or 0 when its probe recorded none
     * @param ?string $hdr the source's HDR transfer function, `pq` or `hlg`; null for SDR
     * @param ?int $dolbyVisionProfile the source's Dolby Vision profile; null for a source without
     *        Dolby Vision, or whose profile is unknown
     * @param bool $playsWhole false for a disc title that FFmpeg reads only in part
     * @param list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool}> $audioStreams
     * @param list<array{key: string, codec: string, language: string, title: string, default: bool, forced: bool, sdh: bool, text: bool}> $subtitleTracks
     * @param ?QualifiedDownloadEncoders $encoders null when no media worker published download encoders
     * @param list<string> $policyTiers the tiers the quality policy qualifies
     * @param ?string $userCap the member's highest download tier; null for no limit
     * @param int $downloadSlots how many downloads may encode at once
     * @param bool $originalPlays whether Media judges that the device plays the source file as it is
     */
    public function __construct(
        public PublicId $video,
        public ?int $width,
        public ?int $height,
        public float $sampleAspectRatio,
        public ?float $duration,
        public ?string $videoCodec,
        public ?string $hdr,
        public ?int $dolbyVisionProfile,
        public bool $discTitle,
        public bool $playsWhole,
        public array $audioStreams,
        public array $subtitleTracks,
        public DownloadDevice $device,
        public ?QualifiedDownloadEncoders $encoders,
        public array $policyTiers,
        public ?string $userCap,
        public bool $downloadsAllowed,
        public int $downloadSlots,
        public bool $originalPlays,
    ) {
    }
}
