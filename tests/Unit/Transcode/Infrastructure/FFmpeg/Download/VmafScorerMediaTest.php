<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\ScoreBasis;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\LibplaceboChain;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Scores generated samples with the image's libvmaf v1 models: SDR samples at two qualities, a
 * frame under the models' smallest side, an HDR10 source's SDR and HDR samples, and HDR copies
 * tone-mapped by libplacebo on lavapipe.
 */
final class VmafScorerMediaTest extends TestCase
{
    use DownloadMedia;

    private const string MASTERING_DISPLAY = 'G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,1)';

    /** Two seconds at 24 fps: every fifth of its 48 frames is scored. */
    private const int FRAMES = 48;

    private const array LOSSLESS = ['-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', 'log-level=error:lossless=1', '-tag:v', 'hvc1'];

    public function testAFaithfulSampleScoresHighAndAStarvedOneLower(): void
    {
        $video = $this->video($this->sdrSource(320, 180), 'libx264');

        $faithful = $this->score($video, 18.0, VmafModel::Desktop);
        $starved = $this->score($video, 50.0, VmafModel::Desktop);

        self::assertCount(10, $faithful);
        self::assertGreaterThan(85.0, self::mean($faithful));
        self::assertLessThan(self::mean($faithful) - 10.0, self::mean($starved));
        self::assertSame(ScoreBasis::Sdr, VmafScorer::basis($video));
    }

    public function testAFrameUnderTheModelsSmallestSideIsScaledUpToItInsteadOfCrashingFFmpeg(): void
    {
        $video = $this->video($this->sdrSource(256, 144), 'libx264');

        self::assertSame([474, 266], VmafScorer::frame($video, VmafModel::Handheld));
        self::assertSame([286, 160], VmafScorer::frame($video, VmafModel::Desktop));
        foreach ([VmafModel::Handheld, VmafModel::Desktop, VmafModel::Television4k] as $model) {
            self::assertGreaterThan(80.0, self::mean($this->score($video, 18.0, $model)), $model->value . ' scores the small sample.');
        }
    }

    public function testTheScoringFrameIsTheSmallerOfTheDisplayAndTheSourceHeight(): void
    {
        $video = $this->video($this->sdrSource(640, 360), 'libx264');

        self::assertSame([640, 360], VmafScorer::frame($video, VmafModel::Desktop));
    }

    public function testAPictureTurnedOnItsSideIsScoredAtTheShapeItShows(): void
    {
        $turned = $this->work . '/turned.mkv';
        self::ffmpeg(['-display_rotation', '90', '-i', $this->sdrSource(640, 360), '-c', 'copy', $turned]);
        $video = $this->video($turned, 'libx264');

        self::assertSame([360, 640], VmafScorer::frame($video, VmafModel::Desktop));
        self::assertGreaterThan(85.0, self::mean($this->score($video, 18.0, VmafModel::Desktop)));
    }

    public function testAnHdrSourceOfAnSdrSampleIsScoredAgainstTheSourceToneMappedAsTheEncodeToneMapsIt(): void
    {
        $video = $this->video($this->hdrSource(), 'libx265', 8, false);

        self::assertSame(ScoreBasis::Sdr, VmafScorer::basis($video));
        self::assertGreaterThan(85.0, self::mean($this->score($video, 18.0, VmafModel::Desktop)), 'An untouched SDR encode of the tone-mapped picture scores as faithful.');
    }

    public function testAnHdrSampleIsScoredOnCopiesToneMappedTheSameWayAsAnSdrApproximation(): void
    {
        $video = $this->video($this->hdrSource(), 'libx265', 10, true);

        self::assertSame(ScoreBasis::SdrApproximation, VmafScorer::basis($video));
        self::assertGreaterThan(85.0, self::mean($this->score($video, 18.0, VmafModel::Desktop)));
    }

    public function testAnHdr10PlusSourceAndItsLosslessCopyWithoutHdr10PlusScoreAlikeOnLibplaceboCopies(): void
    {
        $source = $this->hdr10PlusSource();
        $copy = $this->work . '/copy-hdr10.mp4';
        self::ffmpeg(['-i', $source, '-vf', 'sidedata=mode=delete:type=DYNAMIC_HDR_PLUS', ...self::LOSSLESS, $copy]);
        self::assertContains('HDR Dynamic Metadata SMPTE2094-40 (HDR10+)', self::frameSideData($source));
        self::assertNotContains('HDR Dynamic Metadata SMPTE2094-40 (HDR10+)', self::frameSideData($copy));
        $video = $this->video($source, 'libx265', 10, true);

        $scores = new VmafScorer()->score($video, new Chunk(0, 0, self::FRAMES, 2_000_000), $copy, VmafModel::Desktop, self::lavapipe()) ?? self::fail('The scorer stopped.');

        self::assertGreaterThanOrEqual(99.0, self::mean($scores), 'Both copies take the same tone curve.');
        self::assertSame(ScoreBasis::SdrApproximation, VmafScorer::basis($video));
    }

    public function testASourceWhoseColoursOnlyItsContainerNamesScoresLikeOneWhoseStreamNamesThem(): void
    {
        $tagged = $this->hdrSource();
        $score = fn (string $path): float => self::mean(
            new VmafScorer()->score(self::keptHdr($path), new Chunk(0, 0, self::FRAMES, 2_000_000), $tagged, VmafModel::Desktop, self::lavapipe()) ?? self::fail('The scorer stopped.'),
        );

        self::assertGreaterThanOrEqual($score($tagged) - 0.1, $score(self::withoutStreamColours($tagged, $this->work . '/container.mp4')));
    }

    /**
     * The clip's eight frames are one still picture, which VMAF's motion feature caps below 99 even
     * for a copy scored against itself; that copy's score is the bar.
     */
    public function testAProfile5SourceAndItsLosslessHdr10ConversionScoreAlikeOnLibplaceboCopies(): void
    {
        $source = '/opt/baander/dolby-vision/profile5.mp4';
        $conversion = $this->work . '/profile5-hdr10.mp4';
        self::ffmpeg([...LibplaceboChain::device(''), '-i', $source, '-vf', LibplaceboChain::filter(true, 'yuv420p10le'), ...self::LOSSLESS, $conversion]);
        $score = fn (string $path): float => self::mean(
            new VmafScorer()->score(self::keptHdr($path), new Chunk(0, 0, 8, 333_333), $conversion, VmafModel::Desktop, self::lavapipe()) ?? self::fail('The scorer stopped.'),
        );

        self::assertGreaterThanOrEqual($score($conversion) - 1.0, $score($source));
    }

    /** @return iterable<string, array{bool, ?string, float}> whether the sample keeps HDR, its tier and the least it scores */
    public static function samplesOfALargerSource(): iterable
    {
        yield 'HDR at a tier' => [true, '1080p', 90.0];
        yield 'SDR at the source size' => [false, null, 90.0];
        yield 'SDR at a tier' => [false, '1080p', 75.0];
    }

    #[DataProvider('samplesOfALargerSource')]
    public function testAFineSampleKeepsItsScoreWhenLibplaceboToneMapsTheSourceAndBothAreScaled(bool $hdr, ?string $tier, float $least): void
    {
        $source = $this->hdrSource('testsrc2=s=2560x1440:r=24:d=0.5');
        $input = VideoSourceInput::file($source);
        $sample = new Chunk(0, 0, 12, 500_000);
        $video = new DownloadVideo(
            $input, self::libraryProbe($source), new HdrSideDataProbe()->probe($input), self::softwareEncoder('libx265'), $hdr ? 10 : 8, $hdr,
            $tier === null ? null : QualityTier::fromString($tier), libplacebo: $hdr ? null : self::lavapipe(),
        );
        $encoded = $this->work . '/sample.mp4';
        $result = ProcessExecutor::exec(new DownloadCommandBuilder()->chunk($video, $sample, ChunkRate::quality(12.0), $encoded, 2), 300);
        self::assertSame(0, $result['code'], $result['error']);

        $scores = new VmafScorer()->score($video, $sample, $encoded, VmafModel::Desktop, $hdr ? self::lavapipe() : null) ?? self::fail('The scorer stopped.');

        self::assertGreaterThan($least, self::mean($scores));
    }

    /** @return list<float> */
    private function score(DownloadVideo $video, float $quality, VmafModel $model): array
    {
        $sample = new Chunk(0, 0, self::FRAMES, 2_000_000);
        $encoded = sprintf('%s/sample-%s-%d.mp4', $this->work, $model->value, (int) $quality);
        $result = ProcessExecutor::exec(new DownloadCommandBuilder()->chunk($video, $sample, ChunkRate::quality($quality), $encoded, 2), 300);
        self::assertSame(0, $result['code'], $result['error']);

        return new VmafScorer()->score($video, $sample, $encoded, $model) ?? self::fail('The scorer stopped.');
    }

    /** @param list<float> $scores */
    private static function mean(array $scores): float
    {
        return array_sum($scores) / count($scores);
    }

    private function sdrSource(int $width, int $height): string
    {
        $path = sprintf('%s/source-%dx%d.mkv', $this->work, $width, $height);
        self::ffmpeg([
            '-f', 'lavfi', '-i', sprintf('testsrc2=s=%dx%d:r=24:d=2,noise=alls=8:allf=t', $width, $height),
            '-c:v', 'libx264', '-crf', '12', '-g', '24', '-pix_fmt', 'yuv420p', $path,
        ]);

        return $path;
    }

    private function hdr10PlusSource(): string
    {
        $metadata = $this->work . '/hdr10plus.json';
        file_put_contents($metadata, json_encode([
            'JSONInfo' => ['HDR10plusProfile' => 'B', 'Version' => '1.0'],
            'SceneInfo' => [[
                'BezierCurveData' => ['Anchors' => [102, 205, 307, 410, 512, 614, 717, 819, 922], 'KneePointX' => 0, 'KneePointY' => 0],
                'LuminanceParameters' => [
                    'AverageRGB' => 100,
                    'LuminanceDistributions' => ['DistributionIndex' => [1, 5, 10, 25, 50, 75, 90, 95, 99], 'DistributionValues' => [0, 10, 20, 50, 100, 200, 300, 400, 500]],
                    'MaxScl' => [800, 700, 600],
                ],
                'NumberOfWindows' => 1, 'TargetedSystemDisplayMaximumLuminance' => 400, 'SceneFrameIndex' => 0, 'SceneId' => 0, 'SequenceFrameIndex' => 0,
            ]],
            'SceneInfoSummary' => ['SceneFirstFrameIndex' => [0], 'SceneFrameNumbers' => [self::FRAMES]],
            'ToolInfo' => ['Tool' => 'baander.app', 'Version' => '1'],
        ], JSON_THROW_ON_ERROR));
        $path = $this->work . '/source-hdr10plus.mp4';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=2',
            '-vf', 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv',
            '-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-preset', 'ultrafast', '-g', '24',
            '-x265-params', sprintf('log-level=error:hdr10=1:master-display=%s:max-cll=1000,400:dhdr10-info=%s', self::MASTERING_DISPLAY, $metadata),
            '-tag:v', 'hvc1', $path,
        ]);

        return $path;
    }

    /** @return list<string> the side data types the file's frames carry */
    private static function frameSideData(string $path): array
    {
        $frames = self::probe($path, ['-select_streams', 'v:0', '-show_entries', 'frame_side_data=side_data_type'])['frames'] ?? [];

        return array_merge([], ...array_map(static fn (array $frame): array => array_column($frame['side_data_list'] ?? [], 'side_data_type'), is_array($frames) ? $frames : []));
    }

    /** A 10-bit HEVC download of the source that keeps its HDR, through libplacebo for a profile 5 source. */
    private static function keptHdr(string $source): DownloadVideo
    {
        $input = VideoSourceInput::file($source);
        $picture = new HdrSideDataProbe()->probe($input);

        return new DownloadVideo($input, self::libraryProbe($source), $picture, self::softwareEncoder('libx265'), 10, true, libplacebo: $picture->doviProfile === 5 ? self::lavapipe() : null);
    }

    private static function lavapipe(): LibplaceboDevice
    {
        return new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 19.1.7, 256 bits)', '', ['libx264' => [8], 'libx265' => [8, 10]]);
    }

    /** A clip of 10-bit HEVC at BT.2020 PQ, two seconds long unless its picture says otherwise, its frames carrying HDR10 metadata. */
    private function hdrSource(string $picture = 'testsrc2=s=320x180:r=24:d=2'): string
    {
        $path = $this->work . '/source-pq.mp4';
        self::ffmpeg([
            '-f', 'lavfi', '-i', $picture,
            '-vf', 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv',
            '-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-preset', 'ultrafast', '-g', '24',
            '-x265-params', sprintf('log-level=error:hdr10=1:master-display=%s:max-cll=1000,400', self::MASTERING_DISPLAY),
            '-tag:v', 'hvc1', $path,
        ]);

        return $path;
    }
}
