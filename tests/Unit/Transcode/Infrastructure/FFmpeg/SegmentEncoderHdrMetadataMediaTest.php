<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Tests\Fixtures\Transcode\StreamsHdrSources;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Streams a generated PQ BT.2020 HEVC source whose Matroska track and SEI messages both carry HDR10
 * mastering display and content light metadata, and reads the published video's sample entry and
 * elementary stream. The encoder writes the metadata the filter graph hands it into both, so a picture
 * tone-mapped to BT.709 must reach the encoder without it, and an encode without a tone map keeps it.
 */
final class SegmentEncoderHdrMetadataMediaTest extends TestCase
{
    use StreamsHdrSources;

    private const array ELEMENTARY_FORMATS = ['libx264' => 'h264', 'libx265' => 'hevc', 'libsvtav1' => 'obu'];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-hdr-metadata-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    #[DataProvider('encoders')]
    public function testAStreamToneMappedToBt709CarriesNoHdrMetadata(string $codec): void
    {
        $source = $this->source();
        $probe = $this->libraryProbe($source);
        $encoder = self::encoder($codec);
        $tier = QualityTier::source($probe->width, $probe->height);
        $filters = $encoder->buildVideoFilters($probe, $tier);
        self::assertStringContainsString('tonemap=', $filters);

        $published = $this->stream($encoder, $source, $tier, $filters);

        $stream = $this->probe($published, ['-show_streams'])['streams'][0];
        self::assertSame(['bt709', 'bt709', 'bt709'], [$stream['color_primaries'], $stream['color_transfer'], $stream['color_space']]);
        self::assertSame([], self::hdrMetadata($stream['side_data_list'] ?? []), 'The sample entry carries no HDR metadata.');
        self::assertSame([], $this->elementaryStreamHdrMetadata($published, self::ELEMENTARY_FORMATS[$codec]), 'No frame carries HDR metadata.');
    }

    #[DataProvider('encoders')]
    public function testAStreamWithoutAToneMapKeepsTheHdrMetadata(string $codec): void
    {
        $source = $this->source();
        $probe = $this->libraryProbe($source);

        $published = $this->stream(self::encoder($codec), $source, QualityTier::source($probe->width, $probe->height), '');

        $stream = $this->probe($published, ['-show_streams'])['streams'][0];
        self::assertSame('smpte2084', $stream['color_transfer']);
        self::assertSame(self::HDR_METADATA, self::hdrMetadata($stream['side_data_list'] ?? []));
        self::assertSame(self::HDR_METADATA, $this->elementaryStreamHdrMetadata($published, self::ELEMENTARY_FORMATS[$codec]));
    }

    /** @return iterable<string, array{string}> */
    public static function encoders(): iterable
    {
        yield 'H.264' => ['libx264'];
        yield 'HEVC' => ['libx265'];
        yield 'AV1' => ['libsvtav1'];
    }

    /** One second of 10-bit PQ BT.2020 HEVC whose SEI messages also carry the metadata. */
    private function source(): string
    {
        $source = $this->hdrSource('256x144');
        self::assertSame(self::HDR_METADATA, $this->elementaryStreamHdrMetadata($source, 'hevc'), 'The source SEI carries HDR metadata.');

        return $source;
    }

    private static function encoder(string $codec): SegmentEncoder
    {
        return new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::software($codec));
    }
}
