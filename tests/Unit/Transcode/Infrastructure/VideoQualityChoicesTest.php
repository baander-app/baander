<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure;

use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\QoL\Domain\Service\LearningModel;
use App\QoL\Domain\Service\StreamGovernor;
use App\QoL\Infrastructure\AllowedQualityTiersService;
use App\Tests\Fixtures\QoL\InMemoryAlgorithmProfileStore;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Transcode\QualityLadderPort;
use App\Transcode\Infrastructure\VideoQualityChoices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoQualityChoicesTest extends TestCase
{
    private string $snapshotPath;

    protected function setUp(): void
    {
        $this->snapshotPath = sys_get_temp_dir() . '/baander-quality-choices-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->snapshotPath)) {
            unlink($this->snapshotPath);
        }
    }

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
        yield 'below the smallest tier keeps its own quality' => [320, 240, ['source']];
        yield 'unknown width' => [null, 2160, []];
        yield 'unknown height' => [3840, null, []];
        yield 'zero width' => [0, 2160, []];
    }

    public function testASourceThatShowsUprightGetsEveryTierUpToItsWidthStandingUpright(): void
    {
        $this->withChoices(static function (VideoQualityChoices $choices): void {
            self::assertSame([
                ['id' => 'source', 'label' => 'Source (1080p)', 'width' => 1080, 'height' => 1920],
                ['id' => '360p', 'label' => '360p', 'width' => 360, 'height' => 640],
                ['id' => '480p', 'label' => '480p', 'width' => 480, 'height' => 854],
                ['id' => '720p', 'label' => '720p', 'width' => 720, 'height' => 1280],
                ['id' => '1080p', 'label' => '1080p', 'width' => 1080, 'height' => 1920],
            ], $choices->choices(1080, 1920));
            self::assertSame([
                ['id' => 'source', 'label' => 'Source (576p)', 'width' => 544, 'height' => 576],
                ['id' => '360p', 'label' => '360p', 'width' => 640, 'height' => 360],
                ['id' => '480p', 'label' => '480p', 'width' => 854, 'height' => 480],
            ], $choices->choices(544, 576, 32 / 17), 'a 16:9 broadcast stored taller than wide');
        });
    }

    public function testAnUprightTierNeedsAnEncoderThatTakesItsHeight(): void
    {
        $policy = $this->createStub(AllowedQualityTiersPortInterface::class);
        $policy->method('qualifiedTierNames')->willReturn(['360p', '480p', '720p', '1080p', '1440p', '4K']);
        $tiers = fn(?string $encoder, ?array $measured = null): array => array_column(new VideoQualityChoices($policy, $this->snapshots($encoder, $measured))->choices(2160, 3840), 'id');

        self::assertSame(['source', '360p', '480p', '720p', '1080p', '1440p', '4K'], $tiers('libx265'));
        self::assertSame(['source', '360p', '480p', '720p', '1080p', '1440p', '4K'], $tiers('hevc_vaapi', [8192, 4320]));
        self::assertSame(['source', '360p', '480p', '720p', '1080p'], $tiers('hevc_vaapi'), 'a device never measured above 2304 lines');
        self::assertSame(['source', '360p', '480p', '720p', '1080p'], $tiers(null), 'before a worker reports');
    }

    public function testStableQualityPolicyFiltersTheTiersButNotTheSourceQuality(): void
    {
        $policy = $this->createMock(AllowedQualityTiersPortInterface::class);
        $policy->expects(self::never())->method('allowedTierNames');
        $policy->expects(self::once())->method('qualifiedTierNames')->willReturn(['360p', '720p', '1440p']);
        self::assertSame(
            ['source', '360p', '720p', '1440p'],
            array_column((new VideoQualityChoices($policy, $this->snapshots('libx265')))->choices(3840, 2160), 'id'),
        );
    }

    #[DataProvider('sourceEncodes')]
    public function testASourceEncodeQualifiesThroughTheTierItsBitratesComeFrom(int $width, int $height, bool $encodes): void
    {
        $policy = $this->createStub(AllowedQualityTiersPortInterface::class);
        $policy->method('qualifiedTierNames')->willReturn(['360p', '480p', '720p']);

        self::assertSame($encodes, (new VideoQualityChoices($policy, $this->snapshots('libx265')))->encodesSource($width, $height));
    }

    /** @param array{int, int}|null $measured */
    #[DataProvider('encoderFrames')]
    public function testASourceEncodeNeedsAnEncoderThatTakesTheSourceFrame(?string $encoder, ?array $measured, int $width, int $height, bool $encodes): void
    {
        $policy = $this->createStub(AllowedQualityTiersPortInterface::class);
        $policy->method('qualifiedTierNames')->willReturn(QualityTier::NAMES);

        self::assertSame($encodes, (new VideoQualityChoices($policy, $this->snapshots($encoder, $measured)))->encodesSource($width, $height));
    }

    /** @return iterable<string, array{?string, array{int, int}|null, int, int, bool}> */
    public static function encoderFrames(): iterable
    {
        yield 'wide 5K frame beyond an unmeasured VAAPI encoder' => ['hevc_vaapi', null, 5120, 2160, false];
        yield 'DCI 4K frame within the common frame of VAAPI' => ['hevc_vaapi', null, 4096, 2160, true];
        yield 'wide 5K frame within a VAAPI encoder measured at 8K' => ['hevc_vaapi', [7680, 4320], 5120, 2160, true];
        yield 'wide frame beyond the columns NVENC took' => ['hevc_nvenc', [8192, 4320], 8640, 3600, false];
        yield 'wide frame within the columns NVENC took' => ['hevc_nvenc', [8192, 4320], 7680, 3200, true];
        yield 'wide 5K frame before a worker reports' => [null, null, 5120, 2160, false];
        yield 'wide 5K frame on libx265' => ['libx265', null, 5120, 2160, true];
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function sourceEncodes(): iterable
    {
        yield 'NTSC DVD frame through 480p' => [720, 480, true];
        yield 'frame below the smallest tier through 360p' => [320, 240, true];
        yield 'scope frame through the unqualified 1080p' => [1920, 800, false];
        yield 'full HD frame through the unqualified 1080p' => [1920, 1080, false];
        yield 'crafted 8192x360 frame through the unqualified 1440p, not 360p' => [8192, 360, false];
        yield 'portrait 720x1280 frame through 720p, not 1440p' => [720, 1280, true];
        yield 'no frame' => [0, 1080, false];
    }

    /**
     * @param array{int, int}|null $measured
     * @param list<string> $ids
     * @param list<string> $labels
     */
    #[DataProvider('largeSources')]
    public function testTiersAbove4KFollowTheSourceAndTheWorkersEncoder(
        ?string $encoder,
        ?array $measured,
        int $width,
        int $height,
        array $ids,
        array $labels,
    ): void {
        $snapshots = $this->snapshots($encoder, $measured);
        $governor = new StreamGovernor(new LearningModel(), new QualityLadderPort($snapshots), new InMemoryAlgorithmProfileStore());
        $available = (new VideoQualityChoices(new AllowedQualityTiersService($governor), $snapshots))->choices($width, $height);

        self::assertSame(['source', ...$ids], array_column($available, 'id'));
        self::assertSame([sprintf('Source (%dp)', $height), ...$labels], array_column($available, 'label'));
    }

    /** @return iterable<string, array{?string, array{int, int}|null, int, int, list<string>, list<string>}> */
    public static function largeSources(): iterable
    {
        $through4K = ['360p', '480p', '720p', '1080p', '1440p', '4K'];
        $labels4K = ['360p', '480p', '720p', '1080p', '1440p', '2160p / 4K'];
        yield '8K source on libx265' => ['libx265', null, 7680, 4320, [...$through4K, '6K', '8K'], [...$labels4K, '3456p / 6K', '4320p / 8K']];
        yield '12K source on libx265' => ['libx265', null, 12288, 6912, [...$through4K, '6K', '8K', '10K', '12K'], [...$labels4K, '3456p / 6K', '4320p / 8K', '5760p / 10K', '6912p / 12K']];
        yield '12K source on NVENC HEVC measured at DCI 8K stops at 8K' => ['hevc_nvenc', [8192, 4320], 12288, 6912, [...$through4K, '6K', '8K'], [...$labels4K, '3456p / 6K', '4320p / 8K']];
        yield '12K source on VAAPI measured at 8K offers 8K but not 10K' => ['hevc_vaapi', [7680, 4320], 12288, 6912, [...$through4K, '6K', '8K'], [...$labels4K, '3456p / 6K', '4320p / 8K']];
        yield '8K source on NVENC H.264 stops at 4K' => ['h264_nvenc', null, 7680, 4320, $through4K, $labels4K];
        yield '8K source on an unmeasured VAAPI encoder stops at 4K' => ['hevc_vaapi', null, 7680, 4320, $through4K, $labels4K];
        yield '8K source before a worker reports stops at 4K' => [null, null, 7680, 4320, $through4K, $labels4K];
    }

    /** @param callable(VideoQualityChoices): void $assertions */
    private function withChoices(callable $assertions): void
    {
        $policy = $this->createStub(AllowedQualityTiersPortInterface::class);
        $policy->method('qualifiedTierNames')->willReturn(['360p', '480p', '720p', '1080p', '1440p', '4K']);
        $assertions(new VideoQualityChoices($policy, $this->snapshots('libx265')));
    }

    /**
     * The snapshot store of a worker that reported this encoder and the largest frame it measured, or of
     * one that has not reported.
     *
     * @param array{int, int}|null $measured
     */
    private function snapshots(?string $encoder, ?array $measured = null): WorkerEncoderCapabilitiesSnapshotStore
    {
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath);
        if ($encoder !== null) {
            $profile = EncoderProfile::fromEncoderName($encoder);
            $snapshots->publish($measured === null ? $profile : $profile->withMaxFrame(...$measured), 1.0, 'worker.baander.app');
        }

        return $snapshots;
    }
}
