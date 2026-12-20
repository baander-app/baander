<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Media\Application\DTO\DeliveryDestination;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What the device that will play a download decodes and shows, as its request declares it. Nothing
 * is stored per device.
 */
#[Exclude]
final readonly class DownloadDevice
{
    /** The device as a file destination, which Media's compatibility check reads for the Original. */
    public DeliveryDestination $destination;

    /**
     * @param list<string> $containers
     * @param list<string> $videoCodecs the codecs the device decodes, at 8 bits where the codec has 8-bit support
     * @param list<string> $audioCodecs
     * @param list<string> $pixelFormats
     * @param list<string> $tenBitVideoCodecs the codecs the device decodes at 10 bits; VVC is Main 10 and needs both lists
     * @param list<string> $pqVideoCodecs the codecs the device decodes at 10 bits with the PQ transfer function
     * @param list<string> $hlgVideoCodecs the codecs the device decodes at 10 bits with the HLG transfer function
     * @param list<int> $dolbyVisionProfiles
     *
     * @throws InvalidArgumentException when a list is unbounded or a name is not canonical
     */
    public function __construct(
        array $containers,
        array $videoCodecs,
        array $audioCodecs,
        ?int $maxWidth = null,
        ?int $maxHeight = null,
        ?int $maxAudioChannels = null,
        int $maxBitDepth = 8,
        array $pixelFormats = ['yuv420p', 'yuvj420p', 'nv12'],
        public array $tenBitVideoCodecs = [],
        public array $pqVideoCodecs = [],
        public array $hlgVideoCodecs = [],
        public array $dolbyVisionProfiles = [],
        public bool $hdrDisplay = false,
    ) {
        $this->destination = new DeliveryDestination(
            $containers,
            $videoCodecs,
            $audioCodecs,
            $maxWidth,
            $maxHeight,
            $maxAudioChannels,
            transports: ['file'],
            maxBitDepth: $maxBitDepth,
            supportsHdr: $hdrDisplay,
            pixelFormats: $pixelFormats,
        );
        foreach ([$tenBitVideoCodecs, $pqVideoCodecs, $hlgVideoCodecs] as $codecs) {
            if (count($codecs) > 32 || array_any($codecs, static fn (string $codec): bool => preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $codec) !== 1)) {
                throw new InvalidArgumentException('Media capabilities must use canonical lowercase codec and container names.');
            }
        }
    }

    /** Whether the device decodes the codec at the bit depth: videoCodecs always, and tenBitVideoCodecs for 10-bit output. */
    public function decodes(string $codec, int $bitDepth = 8): bool
    {
        return in_array($codec, $this->destination->videoCodecs, true)
            && ($bitDepth <= 8 || in_array($codec, $this->tenBitVideoCodecs, true));
    }

    /**
     * Whether the device decodes the codec at 10 bits with the transfer function, `pq` or `hlg`, and
     * shows HDR on its display.
     */
    public function showsHdr(string $codec, string $transfer): bool
    {
        $codecs = match ($transfer) {
            'pq' => $this->pqVideoCodecs,
            'hlg' => $this->hlgVideoCodecs,
            default => [],
        };

        return $this->hdrDisplay
            && in_array($codec, $this->tenBitVideoCodecs, true)
            && in_array($codec, $codecs, true);
    }

    public function decodesDolbyVision(int $profile): bool
    {
        return in_array($profile, $this->dolbyVisionProfiles, true);
    }
}
