<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media\Application\Service;

use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\DTO\SpokenSource;
use App\Media\Application\Service\SpokenConversion;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SpokenConversionTest extends TestCase
{
    #[TestWith([320, 128_000])]
    #[TestWith([96, 96_000])]
    public function testARouteLooksForTheConversionThatTheNegotiationAskedFor(int $maxKbps, int $bitrate): void
    {
        $member = new Uuid();
        $source = self::source(3_600_000);
        $complete = AudioRendition::complete(AudioRenditionFormat::Opus, '/part.opus');
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::once())->method('prepare')
            ->with($member, $source->file->publicId->toString(), '/books/part 1.wma', AudioRenditionFormat::Opus, $bitrate, 3_600_000);
        $audio->expects(self::once())->method('openPrepared')
            ->with($source->file->publicId->toString(), '/books/part 1.wma', AudioRenditionFormat::Opus, $bitrate)->willReturn($complete);
        $conversions = $this->conversions($audio, $maxKbps);

        self::assertNull($conversions->prepare($member, $source, AudioRenditionFormat::Opus));
        self::assertSame($complete, $conversions->open($source, AudioRenditionFormat::Opus));
    }

    #[TestWith([AudioRenditionFormat::Opus, 20])]
    #[TestWith([AudioRenditionFormat::Aac, 10])]
    #[TestWith([AudioRenditionFormat::Mp3, 10])]
    public function testNoRouteFollowsAConversionThatTakesTooLong(AudioRenditionFormat $format, int $hours): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::never())->method('openPrepared');
        $conversions = $this->conversions($audio, 320);

        self::assertTrue($conversions->isInTime(self::source($hours * 3_600_000), $format));
        self::assertNull($conversions->open(self::source($hours * 3_600_000 + 1), $format));
    }

    private function conversions(AudioRenditionPortInterface $audio, int $maxKbps): SpokenConversion
    {
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturn($maxKbps);

        return new SpokenConversion($audio, $settings);
    }

    private static function source(int $lengthMs): SpokenSource
    {
        return new SpokenSource(new SpokenFile(new PublicId(), new PublicId(), new Uuid(), '/library/part 1.wma', $lengthMs, 'wmav2', 0, 1), '/books/part 1.wma', MediaContainer::Wma);
    }
}
