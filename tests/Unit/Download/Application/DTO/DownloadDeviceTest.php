<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\DTO;

use App\Download\Application\DTO\DownloadDevice;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DownloadDeviceTest extends TestCase
{
    public function testAStoredDeviceReadsBackAsItsRequestDeclaredIt(): void
    {
        $device = new DownloadDevice(
            containers: ['mp4', 'matroska'],
            videoCodecs: ['h264', 'hevc'],
            audioCodecs: ['aac', 'eac3'],
            maxWidth: 2160,
            maxHeight: 1080,
            maxAudioChannels: 6,
            maxBitDepth: 10,
            pixelFormats: ['yuv420p', 'yuv420p10le'],
            tenBitVideoCodecs: ['hevc'],
            pqVideoCodecs: ['hevc'],
            hlgVideoCodecs: ['hevc'],
            dolbyVisionProfiles: [5, 8],
            hdrDisplay: true,
        );
        /** @var array<string, mixed> $stored */
        $stored = json_decode(json_encode($device->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        self::assertEquals($device, DownloadDevice::fromArray($stored));
    }

    public function testADownloadThatKeptNoDeclarationHasNoDevice(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DownloadDevice::fromArray([]);
    }
}
