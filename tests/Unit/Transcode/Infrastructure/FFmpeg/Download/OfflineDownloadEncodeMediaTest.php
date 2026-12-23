<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Domain\Model\Video;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\DTO\OfflineFileMetadata;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\QualityLevels;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whole downloads of generated sources: what the file carries, and what each failure leaves behind. */
final class OfflineDownloadEncodeMediaTest extends TestCase
{
    use DownloadMedia {
        tearDown as private removeWork;
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        $this->removeWork();
    }

    /** @return iterable<string, array{string, int}> each codec with the highest peak rate its levels allow the frame */
    public static function codecs(): iterable
    {
        yield 'H.264' => ['h264', 1_000_000_000];
        yield 'HEVC' => ['hevc', 240_000_000];
        yield 'AV1' => ['av1', 150_000_000];
        yield 'VVC' => ['vvc', 320_000_000];
    }

    #[DataProvider('codecs')]
    public function testATargetSizeAboveEveryLevelsRateStillMakesAFile(string $codec, int $highestPeak): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=2']);
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source, ['videoCodec' => $codec, 'rateMode' => DownloadRateMode::Size, 'rateValue' => 2 << 30]);

        $bytes = $this->offlineEncode($video, $source)->encode($request, $this->monitor(), self::softwareEncoders());

        self::assertSame(filesize($request->output), $bytes);
        self::assertSame($codec, self::probe($request->output)['streams'][0]['codec_name']);
        $rate = (int) ChunkManifest::load($request->workDirectory)?->chunkBitrate(0);
        self::assertGreaterThan(0, $rate);
        self::assertLessThanOrEqual($highestPeak, $rate * 1.5);
    }

    public function testVvencTakesAnAverageRateWhosePeakIsNoWholeNumber(): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=1']);
        $video = $this->video($source, 'libvvenc', 10);
        $command = new DownloadCommandBuilder()->chunk($video, new Chunk(0, 0, 24, 1_000_000), ChunkRate::average(DownloadRateMode::Size, 300_001), $this->work . '/chunk.mp4', 2);

        $result = ProcessExecutor::exec($command, 300);

        self::assertSame(0, $result['code'], $result['error']);
        self::assertContains('450002', $command);
    }

    public function testASparseSourceKeepsEveryFrameInTheChunksAfterTheFirst(): void
    {
        $source = $this->work . '/source.mkv';
        // FFmpeg takes the later audio for the container's start, so the probe states the video's own.
        self::ffmpeg([
            '-itsoffset', '3', '-f', 'lavfi', '-i', 'nullsrc=s=320x180:r=1/2:d=40,geq=lum=30+N*10:cb=128:cr=128', '-itsoffset', '5', '-f', 'lavfi', '-i', 'sine=d=30',
            '-c:v', 'libx264', '-bf', '0', '-g', '2', '-pix_fmt', 'yuv420p', '-c:a', 'aac', $source,
        ]);
        self::assertGreaterThan(0.0, self::libraryProbe($source)->sourceTimestampOrigin);
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source);

        $this->offlineEncode($video, $source, planner: new ChunkPlanner(chunkSeconds: 8.0, tailChunkSeconds: 8.0))->encode($request, $this->monitor(), self::softwareEncoders());

        self::assertGreaterThan(2, count(ChunkManifest::load($request->workDirectory)?->plan->chunks ?? []));
        $raw = $this->work . '/luma.raw';
        self::ffmpeg(['-i', $request->output, '-vf', 'extractplanes=y,crop=1:1:160:90', '-fps_mode', 'passthrough', '-f', 'rawvideo', $raw]);
        $luma = array_values(unpack('C*', (string) file_get_contents($raw)) ?: []);
        self::assertCount(20, $luma);
        foreach ($luma as $frame => $level) {
            self::assertEqualsWithDelta(30 + 10 * $frame, $level, 3, 'Frame ' . $frame);
        }
    }

    public function testASourceWithoutKeyframesFailsAsTheDownloadsOwnFailure(): void
    {
        $complete = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=4'], ['-g', '600']);
        $source = $this->work . '/no-keyframes.mkv';
        self::ffmpeg(['-i', $complete, '-ss', '1', '-c', 'copy', '-copyinkf', $source]);
        $video = Video::create($source, 'content');
        $encode = $this->offlineEncode($video, $source);

        self::assertEncodeFails(OfflineEncodeError::EncodeFailed, fn () => $encode->encode($this->encodeRequest($video, $source), $this->monitor(), self::softwareEncoders()), 'no keyframe');
        self::assertEncodeFails(OfflineEncodeError::EncodeFailed, fn () => $encode->estimate($this->estimateRequest($video, $source), $this->monitor(), self::softwareEncoders()), 'no keyframe');
    }

    public function testAVideoWithoutAudioIsEstimatedAndEncodedToASize(): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=640x360:r=24:d=8']);
        $video = Video::create($source, 'content');
        $encode = $this->offlineEncode($video, $source);
        $target = 1_500_000;
        $request = $this->encodeRequest($video, $source, ['rateMode' => DownloadRateMode::Size, 'rateValue' => $target]);

        $estimate = $encode->estimate($this->estimateRequest($video, $source), $this->monitor(), self::softwareEncoders());
        $bytes = $encode->encode($request, $this->monitor(), self::softwareEncoders());

        self::assertGreaterThan(0, $estimate?->estimatedBytes);
        self::assertSame(['video'], array_column(self::probe($request->output)['streams'], 'codec_type'));
        self::assertLessThanOrEqual($target * 1.02, $bytes);
        self::assertGreaterThan($target * 0.9, $bytes);
    }

    public function testASourceReplacedBetweenTwoChunksFailsAsChangedBeforeTheJoin(): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=8']);
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source);
        $reports = [];
        $monitor = $this->monitorThat(static function (OfflineEncodeStage $stage, int $percent) use ($source, &$reports): void {
            if ($percent === 50) {
                touch($source, time() + 60);
            }
            $reports[] = [$stage, $percent];
        });

        self::assertEncodeFails(OfflineEncodeError::SourceChanged, fn () => $this->offlineEncode($video, $source, planner: new ChunkPlanner(chunkSeconds: 4.0, tailChunkSeconds: 4.0))->encode($request, $monitor, self::softwareEncoders()));

        self::assertSame([[OfflineEncodeStage::Video, 0], [OfflineEncodeStage::Video, 50], [OfflineEncodeStage::Video, 100]], $reports, 'Both chunks closed; the join did not start.');
        self::assertFileDoesNotExist($request->output);
    }

    public function testAResumedEncodeReportsTheVideoItHoldsAndNoAudioAgain(): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=8', '-f', 'lavfi', '-i', 'sine=d=8', '-c:a', 'aac']);
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source, ['audioStreams' => [1]]);
        $encode = $this->offlineEncode($video, $source, planner: new ChunkPlanner(chunkSeconds: 4.0, tailChunkSeconds: 4.0));
        /** @var list<array{OfflineEncodeStage, int}> $reports */
        $reports = [];
        $monitor = $this->createStub(OfflineEncodeMonitorInterface::class);
        $monitor->method('proceed')->willReturnCallback(static function () use (&$reports): bool {
            return array_last($reports) !== [OfflineEncodeStage::Video, 50];
        });
        $monitor->method('progress')->willReturnCallback(static function (OfflineEncodeStage $stage, int $percent) use (&$reports): void {
            $reports[] = [$stage, $percent];
        });

        self::assertNull($encode->encode($request, $monitor, self::softwareEncoders()));
        self::assertSame([[OfflineEncodeStage::Audio, 0], [OfflineEncodeStage::Audio, 100], [OfflineEncodeStage::Video, 0], [OfflineEncodeStage::Video, 50]], $reports);

        $reports = [];
        $resumed = $this->monitorThat(static function (OfflineEncodeStage $stage, int $percent) use (&$reports): void {
            $reports[] = [$stage, $percent];
        });
        self::assertGreaterThan(0, $encode->encode($request, $resumed, self::softwareEncoders()));
        self::assertSame([[OfflineEncodeStage::Video, 50], [OfflineEncodeStage::Video, 100]], array_slice($reports, 0, 2));
    }

    public function testASourceReplacedWhileTheLastChunkIsEncodedAgainFailsAsChanged(): void
    {
        [$source, $target] = $this->sourceOverItsTarget();
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source, ['rateMode' => DownloadRateMode::Size, 'rateValue' => $target]);
        $monitor = $this->monitorThat(static function (OfflineEncodeStage $stage) use ($source): void {
            if ($stage === OfflineEncodeStage::Finishing) {
                touch($source, time() + 60);
            }
        });

        self::assertEncodeFails(OfflineEncodeError::SourceChanged, fn () => $this->offlineEncode($video, $source)->encode($request, $monitor, self::softwareEncoders()));
        self::assertSame(1, ChunkManifest::load($request->workDirectory)?->retries());
    }

    public function testAFileThatStaysOverItsTargetFailsAndTheNextRunMayTryAgain(): void
    {
        [$source, $target] = $this->sourceOverItsTarget();
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source, ['rateMode' => DownloadRateMode::Size, 'rateValue' => $target]);
        $joins = 0;
        $monitor = $this->monitorThat(static function (OfflineEncodeStage $stage) use (&$joins): void {
            $joins += (int) ($stage === OfflineEncodeStage::Finishing);
        });
        $encode = fn () => $this->offlineEncode($video, $source)->encode($request, $monitor, self::softwareEncoders());

        self::assertEncodeFails(OfflineEncodeError::TargetExceeded, $encode);
        self::assertSame([3, 0], [$joins, ChunkManifest::load($request->workDirectory)?->retries()], 'Two retries, whose count ends with the failure.');

        self::assertEncodeFails(OfflineEncodeError::TargetExceeded, $encode);
        self::assertSame(6, $joins, 'A second run joins the closed chunks and takes its own two retries.');
    }

    /** @return iterable<string, array{string}> a file of the work directory whose writes find the disk full */
    public static function filesOnAFullDisk(): iterable
    {
        yield 'the packet index' => ['packets.txt'];
        yield 'the second chunk' => ['chunk-00001.mp4.part'];
    }

    #[DataProvider('filesOnAFullDisk')]
    public function testAFullDiskIsNamedAndTheClosedChunksStay(string $file): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=8']);
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source);
        mkdir($request->workDirectory);
        symlink('/dev/full', $request->workDirectory . '/' . $file);
        $encode = $this->offlineEncode($video, $source, planner: new ChunkPlanner(chunkSeconds: 4.0, tailChunkSeconds: 4.0));

        self::assertEncodeFails(OfflineEncodeError::ServerStorageFull, fn () => $encode->encode($request, $this->monitor(), self::softwareEncoders()));
        self::assertSame($file === 'packets.txt' ? [] : [$request->workDirectory . '/chunk-00000.mp4'], glob($request->workDirectory . '/chunk-*.mp4'));

        @unlink($request->workDirectory . '/' . $file);
        self::assertGreaterThan(0, $encode->encode($request, $this->monitor(), self::softwareEncoders()), 'The encode goes on once there is room.');
    }

    /** @return iterable<string, array{string}> a command by what its arguments hold */
    public static function commandsAtTheDeadline(): iterable
    {
        yield 'the packet index' => ['packets.txt'];
        yield 'the audio track' => ['audio-1.mp4.part'];
        yield 'the audio track\'s packet count' => ['stream=nb_frames '];
        yield 'a chunk' => ['-f mp4 %s/chunk-00000.mp4.part'];
        yield 'a chunk\'s header' => ['extradata_hash'];
        yield 'the join' => ['chunks.ffconcat'];
        yield 'the finished file\'s check' => ['-count_packets'];
    }

    #[DataProvider('commandsAtTheDeadline')]
    public function testACommandAtItsRunTimeLimitIsNamedWhereverItRuns(string $command): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=2', '-f', 'lavfi', '-i', 'sine=d=2'], ['-c:a', 'aac']);
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source, ['audioStreams' => [1], 'rateMode' => DownloadRateMode::Size, 'rateValue' => 400_000]);
        $encode = $this->offlineEncode($video, $source);
        $needle = str_replace('%s', $request->workDirectory, $command);
        ProcessExecutor::configureNativeExecution(new ScriptedNativeExecution(static fn (string $arguments): ?string => str_contains($arguments, $needle) ? 'Native execution deadline exceeded.' : null));

        self::assertEncodeFails(OfflineEncodeError::RunTimeExceeded, fn () => $encode->encode($request, $this->monitor(), self::softwareEncoders()));
    }

    public function testACommandThatMayStillRunLeavesTheEncodeAsItIs(): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=2']);
        $video = Video::create($source, 'content');
        $encode = $this->offlineEncode($video, $source);
        $lost = static fn (bool $uncertain): ScriptedNativeExecution => new ScriptedNativeExecution(static fn (): never => throw new NativeExecutionException('The daemon is gone.', $uncertain));

        ProcessExecutor::configureNativeExecution($lost(false));
        self::assertEncodeFails(OfflineEncodeError::EncodeFailed, fn () => $encode->encode($this->encodeRequest($video, $source), $this->monitor(), self::softwareEncoders()), 'The daemon is gone.');

        ProcessExecutor::configureNativeExecution($lost(true));
        $this->expectException(NativeExecutionException::class);
        $encode->estimate($this->estimateRequest($video, $source), $this->monitor(), self::softwareEncoders());
    }

    /** @return iterable<string, array{list<string>, string, float}> how a copied track is made, its codec and where the video starts */
    public static function copiedTracks(): iterable
    {
        foreach (['ac3' => ['ac3'], 'eac3' => ['eac3'], 'flac' => ['flac'], 'opus' => ['libopus']] as $codec => $encoder) {
            yield $codec => [$encoder, $codec, 0.0];
            yield $codec . ', the video from 1.5 s' => [$encoder, $codec, 1.5];
        }
    }

    /** @param list<string> $encoder */
    #[DataProvider('copiedTracks')]
    public function testATrackTheDevicePlaysIsCopiedAndStartsAndEndsWithTheVideo(array $encoder, string $codec, float $videoStart): void
    {
        $source = $this->source(
            ['-itsoffset', (string) $videoStart, '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=6', '-f', 'lavfi', '-i', 'sine=r=48000:d=9,aformat=channel_layouts=stereo'],
            ['-c:a', ...$encoder],
        );
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source, ['audioStreams' => [1], 'copiedAudioStreams' => [1]]);

        $this->offlineEncode($video, $source)->encode($request, $this->monitor(), self::softwareEncoders());

        [$picture, $sound] = self::probe($request->output)['streams'];
        self::assertSame($codec, $sound['codec_name']);
        $packets = self::probe($request->output, ['-select_streams', 'a:0', '-show_entries', 'packet=pts_time,duration_time'])['packets'];
        $last = $packets[array_key_last($packets)];
        self::assertEqualsWithDelta((float) $picture['start_time'], max(0.0, (float) $packets[0]['pts_time']), 0.1, 'FLAC packets last up to 96 ms.');
        self::assertEqualsWithDelta((float) $picture['duration'], (float) $last['pts_time'] + (float) $last['duration_time'], 0.1);
    }

    public function testATrackTheDeviceDoesNotPlayOrMp4DoesNotCarryIsConverted(): void
    {
        $source = $this->source(
            ['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=2', '-f', 'lavfi', '-i', 'sine=r=48000:d=2,aformat=channel_layouts=stereo'],
            ['-map', '0', '-map', '1', '-map', '1', '-c:a:0', 'ac3', '-c:a:1', 'libvorbis', '-metadata:s:a:0', 'language=pt-BR', '-metadata:s:a:1', 'language=en', '-metadata:s:a:1', 'title=Commentary'],
        );
        $video = Video::create($source, 'content');
        $request = $this->encodeRequest($video, $source, ['audioStreams' => [1, 2], 'copiedAudioStreams' => [2]]);

        $this->offlineEncode($video, $source)->encode($request, $this->monitor(), self::softwareEncoders());

        $streams = self::probe($request->output)['streams'];
        self::assertSame(['h264', 'aac', 'aac'], array_column($streams, 'codec_name'));
        self::assertSame(['por', 'eng'], [$streams[1]['tags']['language'] ?? 'und', $streams[2]['tags']['language'] ?? 'und'], 'MP4 holds only three-letter codes.');
        self::assertSame([null, 'Commentary'], [$streams[1]['tags']['name'] ?? null, $streams[2]['tags']['name'] ?? null]);
    }

    public function testTheEstimatePredictsACopiedTrackAtItsOwnRateThoughItsContainerStatesNone(): void
    {
        $source = $this->source(
            ['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=8', '-f', 'lavfi', '-i', 'anoisesrc=r=48000:d=8,aformat=channel_layouts=stereo'],
            ['-c:a', 'flac'],
        );
        $video = Video::create($source, 'content');
        $encode = $this->offlineEncode($video, $source);
        $audioBytes = array_sum(array_column(self::probe($source, ['-select_streams', 'a:0', '-show_entries', 'packet=size'])['packets'], 'size'));
        $estimate = fn (array $audio, array $copied): int => (int) $encode->estimate($this->estimateRequest($video, $source, $audio, $copied), $this->monitor(), self::softwareEncoders())?->estimatedBytes;

        $silent = $estimate([], []);
        self::assertSame(0, self::libraryProbe($source)->audioStreams[0]->bitrate);
        self::assertEqualsWithDelta($audioBytes, $estimate([1], [1]) - $silent, 0.05 * $audioBytes);
        self::assertEqualsWithDelta(192_000 / 8 * 8, $estimate([1], []) - $silent, 10_000, 'A converted track takes the AAC rate.');
    }

    public function testTheFileCarriesTheTitlesTagsAndCoverAndItsSizeCountsThem(): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=640x360:r=24:d=8']);
        $video = Video::create($source, 'content');
        // The name says nothing about the picture's format.
        $poster = $this->work . '/poster';
        self::ffmpeg(['-f', 'lavfi', '-i', 'nullsrc=s=600x900,geq=random(1)*255:128:128', '-frames:v', '1', '-q:v', '2', '-f', 'image2', '-c:v', 'mjpeg', $poster]);
        $target = 1_500_000;
        $request = $this->encodeRequest($video, $source, [
            'rateMode' => DownloadRateMode::Size,
            'rateValue' => $target,
            'metadata' => new OfflineFileMetadata('The Ice Pilot', '2024-03-01', 'Northern Lights', 2, 3, $poster),
        ]);

        $bytes = $this->offlineEncode($video, $source)->encode($request, $this->monitor(), self::softwareEncoders());

        $file = self::probe($request->output);
        $tags = ['title' => 'The Ice Pilot', 'date' => '2024-03-01', 'show' => 'Northern Lights', 'season_number' => '2', 'episode_sort' => '3', 'episode_id' => 'S02E03'];
        self::assertEquals($tags, array_intersect_key($file['format']['tags'], $tags));
        self::assertSame(['h264', 'mjpeg'], array_column($file['streams'], 'codec_name'));
        self::assertSame(1, $file['streams'][1]['disposition']['attached_pic']);
        self::assertGreaterThan(200_000, filesize($poster), 'The cover takes more than the size mode\'s tolerance.');
        self::assertLessThanOrEqual($target * 1.02, $bytes);
        self::assertSame(0, ChunkManifest::load($request->workDirectory)?->retries(), 'The budget held without encoding a chunk again.');
    }

    public function testAPosterThatIsNoPictureLeavesTheFileWithoutACover(): void
    {
        $source = $this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=1']);
        $video = Video::create($source, 'content');
        $poster = $this->work . '/poster.jpg';
        file_put_contents($poster, 'not a picture');
        $request = $this->encodeRequest($video, $source, ['metadata' => new OfflineFileMetadata('Untitled', cover: $poster)]);

        $this->offlineEncode($video, $source)->encode($request, $this->monitor(), self::softwareEncoders());

        self::assertCount(1, self::probe($request->output)['streams']);
    }

    /**
     * @param list<string> $inputs
     * @param list<string> $options
     */
    private function source(array $inputs, array $options = []): string
    {
        $path = $this->work . '/source.mkv';
        self::ffmpeg([...$inputs, '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-g', '24', ...$options, $path]);

        return $path;
    }

    /** @return array{string, int} six frames, and a size below what the MP4 boxes and x264's coarsest quantizer take */
    private function sourceOverItsTarget(): array
    {
        return [$this->source(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=0.25']), 1_000];
    }

    /**
     * @param list<int> $audio
     * @param list<int> $copied
     */
    private function estimateRequest(Video $video, string $source, array $audio = [], array $copied = []): OfflineEstimateRequest
    {
        clearstatcache(true, $source);

        return new OfflineEstimateRequest(
            $video->getId(), 'content', (int) filesize($source), (int) filemtime($source), 'source', 'h264', QualityLevels::STANDARD,
            $audio, $copied, false, null, VmafModel::cases()[0], $this->work . '/samples', 2,
        );
    }

    /** @param callable(OfflineEncodeStage, int): void $progress */
    private function monitorThat(callable $progress): OfflineEncodeMonitorInterface
    {
        $monitor = $this->createStub(OfflineEncodeMonitorInterface::class);
        $monitor->method('proceed')->willReturn(true);
        $monitor->method('progress')->willReturnCallback($progress);

        return $monitor;
    }
}
