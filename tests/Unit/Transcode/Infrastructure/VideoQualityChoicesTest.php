<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure;

use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Transcode\Infrastructure\VideoQualityChoices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoQualityChoicesTest extends TestCase
{
    public function testQualifiedEncoderOffersAllCanonicalChoices(): void
    {
        $this->withChoices( function (VideoQualityChoices $choices): void {
            $available = $choices->choices(3840, 2160);
            self::assertSame(['source', '360p', '480p', '720p', '1080p', '1440p', '4K'], array_column($available, 'id'));
            self::assertSame(['id' => 'source', 'label' => 'Source (2160p)', 'width' => 3840, 'height' => 2160], $available[0]);
            self::assertSame(['id' => '4K', 'label' => '2160p / 4K', 'width' => 3840, 'height' => 2160], $available[6]);
        });
    }

    /** @param list<string> $ids */
    #[DataProvider('sourceDimensions')]
    public function testTheSourceQualityLeadsTheTiersNoTallerThanTheSource(?int $width, ?int $height, array $ids): void
    {
        $this->withChoices( static function (VideoQualityChoices $choices) use ($width, $height, $ids): void {
            $available = $choices->choices($width, $height);
            self::assertSame($ids, array_column($available, 'id'));
            if ($ids !== []) {
                self::assertSame(['id' => 'source', 'label' => sprintf('Source (%dp)', $height), 'width' => $width, 'height' => $height], $available[0]);
            }
        });
    }

    /** @return iterable<string, array{?int, ?int, list<string>}> */
    public static function sourceDimensions(): iterable
    {
        yield 'NTSC DVD frame, 4:3 or anamorphic 16:9' => [720, 480, ['source', '360p', '480p']];
        yield 'PAL DVD frame' => [720, 576, ['source', '360p', '480p']];
        yield 'full HD' => [1920, 1080, ['source', '360p', '480p', '720p', '1080p']];
        yield '4:3 HD' => [1440, 1080, ['source', '360p', '480p', '720p', '1080p']];
        yield 'scope' => [1920, 800, ['source', '360p', '480p', '720p']];
        yield 'ultrawide' => [3840, 1600, ['source', '360p', '480p', '720p', '1080p', '1440p']];
        yield 'square' => [1080, 1080, ['source', '360p', '480p', '720p', '1080p']];
        yield 'portrait keeps tiers no wider than itself' => [1080, 1920, ['source', '360p', '480p']];
        yield 'below the smallest tier keeps its own quality' => [320, 240, ['source']];
        yield 'unknown width' => [null, 2160, []];
        yield 'unknown height' => [3840, null, []];
        yield 'zero width' => [0, 2160, []];
    }

    public function testStableQualityPolicyFiltersTheTiersButNotTheSourceQuality(): void
    {
        $policy = $this->createMock(AllowedQualityTiersPortInterface::class);
        $policy->expects(self::never())->method('allowedTierNames');
        $policy->expects(self::once())->method('qualifiedTierNames')->willReturn(['360p', '720p', '1440p']);
        self::assertSame(
            ['source', '360p', '720p', '1440p'],
            array_column((new VideoQualityChoices($policy))->choices(3840, 2160), 'id'),
        );
    }

    #[DataProvider('sourceEncodes')]
    public function testASourceEncodeQualifiesThroughTheTierItsBitratesComeFrom(int $width, int $height, bool $encodes): void
    {
        $policy = $this->createStub(AllowedQualityTiersPortInterface::class);
        $policy->method('qualifiedTierNames')->willReturn(['360p', '480p', '720p']);

        self::assertSame($encodes, (new VideoQualityChoices($policy))->encodesSource($width, $height));
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function sourceEncodes(): iterable
    {
        yield 'NTSC DVD frame through 480p' => [720, 480, true];
        yield 'frame below the smallest tier through 360p' => [320, 240, true];
        yield 'scope frame through the unqualified 1080p' => [1920, 800, false];
        yield 'full HD frame through the unqualified 1080p' => [1920, 1080, false];
        yield 'no frame' => [0, 1080, false];
    }

    /** @param callable(VideoQualityChoices): void $assertions */
    private function withChoices(callable $assertions): void
    {
        $policy = $this->createStub(AllowedQualityTiersPortInterface::class);
        $policy->method('qualifiedTierNames')->willReturn(['360p', '480p', '720p', '1080p', '1440p', '4K']);
        $assertions(new VideoQualityChoices($policy));
    }
}
