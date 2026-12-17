<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\SourcePicture;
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

    public function testAnUnknownSampleAspectRatioIsSquare(): void
    {
        self::assertEquals(new SourcePicture(), HdrSideDataProbe::picture(['streams' => [['sample_aspect_ratio' => '0:1']]]));
        self::assertEquals(new SourcePicture(), HdrSideDataProbe::picture([]));
    }
}
