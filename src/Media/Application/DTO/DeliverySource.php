<?php

declare(strict_types=1);

namespace App\Media\Application\DTO;

use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\MediaContainer;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class DeliverySource
{
    public function __construct(
        public ?string $container,
        public ?string $videoCodec,
        public ?int $videoStreamIndex,
        public ?string $audioCodec,
        public ?int $audioStreamIndex,
        public ?int $audioChannels,
        public ?int $width = null,
        public ?int $height = null,
        public bool $video = true,
        public ?int $bitDepth = null,
        public ?bool $hdr = null,
        public ?string $pixelFormat = null,
        public bool $audioSelectionRequiresRemux = false,
        public bool $hasSubtitles = false,
        /**
         * A title of a disc backup, which only FFmpeg's disc input opens, so it is never an original file;
         * a Blu-ray title can be a copy with its audio converted, while a DVD title is always encoded.
         */
        public ?DiscTitle $discTitle = null,
        /** The width of a pixel as it shows, in units of its height. */
        public float $sampleAspectRatio = 1.0,
    ) {
    }

    /**
     * The name a destination lists for a container: the demuxer's, except where one demuxer reads several.
     * A probed format that no container of its kind is read by has no name, so it is never an original.
     */
    public static function containerName(?MediaContainer $container): ?string
    {
        return match ($container) {
            null => null,
            MediaContainer::Mpeg4, MediaContainer::Mpeg4Audio => 'mp4',
            MediaContainer::QuickTime => 'mov',
            MediaContainer::WebM => 'webm',
            default => $container->demuxer(),
        };
    }
}
