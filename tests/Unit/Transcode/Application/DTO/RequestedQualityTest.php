<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\DTO;

use App\Media\Application\DTO\DeliveryDestination;
use App\Transcode\Application\DTO\RequestedQuality;
use PHPUnit\Framework\TestCase;

final class RequestedQualityTest extends TestCase
{
    public function testTheSourceQualityHasNoFrameOfItsOwnAndFitsAnyFramedSource(): void
    {
        foreach (['source', 'Source', 'SOURCE'] as $name) {
            $quality = RequestedQuality::fromString($name);
            self::assertSame('source', $quality->id);
            self::assertTrue($quality->isSource());
            self::assertNull($quality->width);
            self::assertNull($quality->height);
        }
        $source = RequestedQuality::fromString('source');
        self::assertTrue($source->fitsSource(320, 240), 'a frame below every tier');
        self::assertTrue($source->fitsSource(1080, 1920), 'a portrait frame');
        self::assertFalse($source->fitsSource(0, 1080));
        self::assertFalse($source->fitsSource(1920, 1));
    }

    public function testATierKeepsItsFrame(): void
    {
        $tier = RequestedQuality::fromString('2160p');

        self::assertSame(['4K', 3840, 2160], [$tier->id, $tier->width, $tier->height]);
        self::assertFalse($tier->isSource());
        self::assertFalse($tier->fitsSource(1920, 1080));
    }

    public function testADestinationAcceptsTheSourceQualityUnderItsCanonicalName(): void
    {
        self::assertSame('source', new DeliveryDestination(['mp4'], qualityTier: 'Source')->qualityTier);
        self::assertSame('source', new DeliveryDestination(['mp4'], qualityTier: '1080p')->withQualityTier('source')->qualityTier);
        $this->expectException(\InvalidArgumentException::class);
        new DeliveryDestination(['mp4'], qualityTier: 'original');
    }
}
