<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\ScoreBasis;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\TestCase;

/**
 * Scores generated samples with the image's libvmaf v1 models: SDR samples at two qualities, a
 * frame under the models' smallest side, and an HDR10 source's SDR and HDR samples.
 */
final class VmafScorerMediaTest extends TestCase
{
    use DownloadMedia;

    private const string MASTERING_DISPLAY = 'G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,1)';

    /** Two seconds at 24 fps: every fifth of its 48 frames is scored. */
    private const int FRAMES = 48;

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

    /** @return list<float> */
    private function score(DownloadVideo $video, float $quality, VmafModel $model): array
    {
        $sample = new Chunk(0, 0, self::FRAMES);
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

    /** Two seconds of 10-bit HEVC at BT.2020 PQ, its frames carrying HDR10 metadata. */
    private function hdrSource(): string
    {
        $path = $this->work . '/source-pq.mp4';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=2',
            '-vf', 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv',
            '-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-preset', 'ultrafast', '-g', '24',
            '-x265-params', sprintf('log-level=error:hdr10=1:master-display=%s:max-cll=1000,400', self::MASTERING_DISPLAY),
            '-tag:v', 'hvc1', $path,
        ]);

        return $path;
    }
}
