<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\SourcePicture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HdrSideDataProbeTest extends TestCase
{
    public function testADolbyVisionStreamNamesItsProfileAndItsFirstFramesHdr10Metadata(): void
    {
        $probe = [
            'streams' => [[
                'sample_aspect_ratio' => '1:1',
                'side_data_list' => [
                    ['side_data_type' => 'DOVI configuration record', 'dv_version_major' => 1, 'dv_profile' => 8, 'dv_bl_signal_compatibility_id' => 1],
                ],
            ]],
            'frames' => [[
                'side_data_list' => [
                    ['side_data_type' => 'Mastering display metadata'],
                    ['side_data_type' => 'Content light level metadata'],
                    ['side_data_type' => 'Dolby Vision RPU Data'],
                ],
            ]],
        ];

        self::assertEquals(new SourcePicture(1, 1, 8, true, true), HdrSideDataProbe::picture($probe));
    }

    public function testAnAnamorphicSdrStreamHasItsSampleAspectRatioAndNoHdrMetadata(): void
    {
        self::assertEquals(new SourcePicture(32, 27), HdrSideDataProbe::picture(['streams' => [['sample_aspect_ratio' => '32:27']]]));
    }

    /** @param list<int> $rotations the stream's display matrix, then the first frame's */
    #[DataProvider('rotations')]
    public function testAQuarterTurnInvertsTheSampleAspectRatio(array $rotations, SourcePicture $picture): void
    {
        $matrices = array_map(static fn (int $rotation): array => ['side_data_type' => 'Display Matrix', 'rotation' => $rotation], $rotations);

        self::assertEquals($picture, HdrSideDataProbe::picture([
            'streams' => [['sample_aspect_ratio' => '16:15', 'side_data_list' => array_slice($matrices, 0, 1)]],
            'frames' => [['side_data_list' => array_slice($matrices, 1)]],
        ]));
    }

    /** @return iterable<string, array{list<int>, SourcePicture}> */
    public static function rotations(): iterable
    {
        yield 'a quarter turn' => [[90], new SourcePicture(15, 16)];
        yield 'a quarter turn the other way' => [[-90, -90], new SourcePicture(15, 16)];
        yield 'upside down' => [[-180, -180], new SourcePicture(16, 15)];
        yield 'upright' => [[0, 0], new SourcePicture(16, 15)];
        yield 'an upright frame in a stream turned a quarter' => [[-90, 0], new SourcePicture(16, 15, quarterTurn: true)];
        yield 'a frame turned a quarter in an upright stream' => [[0, 90], new SourcePicture(15, 16, quarterTurn: true)];
    }

    public function testAnUnknownSampleAspectRatioIsSquare(): void
    {
        self::assertEquals(new SourcePicture(), HdrSideDataProbe::picture(['streams' => [['sample_aspect_ratio' => '0:1']]]));
        self::assertEquals(new SourcePicture(), HdrSideDataProbe::picture([]));
    }
}
