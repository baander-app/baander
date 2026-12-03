<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Swoole;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\CopySourceTiming;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Swoole\TranscodeProcessPool;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class TranscodeProcessPoolTest extends TestCase
{
    #[TestWith(['remux'])]
    #[TestWith(['transcode'])]
    public function testHelpersQueueUntilThePreviousNativeAttemptIsReleased(string $capability): void
    {
        $submitted = [];
        $released = [];
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $argv) use (&$submitted): NativeExecutionHandle {
            $submitted[] = $argv;
            return new NativeExecutionHandle(str_repeat('a', 64), count($submitted));
        });
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => 'metadata']);
        $client->method('release')->willReturnCallback(static function (NativeExecutionHandle $handle) use (&$released): bool {
            $released[] = $handle->attempt;
            return true;
        });
        $pool = new TranscodeProcessPool($client, new NullLogger(), new JsonEncoder(), $capability === 'remux' ? new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2) : new DeploymentProfile());
        $job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), '/cache', Uuid::generate());
        $first = $pool->probeVideo($job, VideoSourceInput::file('/media/first.mkv'), 1);
        $second = $pool->probeVideo($job, VideoSourceInput::file('/media/second.mkv'), 2);
        self::assertCount(1, $submitted);
        self::assertNull($pool->readResult($second));
        self::assertSame(['status' => 'ok', 'data' => 'metadata'], $pool->readResult($first));
        self::assertSame([1], $released);
        self::assertCount(2, $submitted);
        self::assertSame('/media/second.mkv', array_last($submitted[1]));
        self::assertSame(['status' => 'ok', 'data' => 'metadata'], $pool->readResult($second));
        self::assertSame([1, 2], $released);
    }

    public function testLibraryProbesAndThePublishedPresentationProbeOpenTheirOwnContainerKinds(): void
    {
        $submitted = [];
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $argv) use (&$submitted): NativeExecutionHandle {
            $submitted[] = $argv;
            return new NativeExecutionHandle(str_repeat('a', 64), count($submitted));
        });
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => '{}']);
        $client->method('release')->willReturn(true);
        $pool = new TranscodeProcessPool($client, new NullLogger(), new JsonEncoder(), new DeploymentProfile());
        $job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), '/cache', Uuid::generate());

        foreach ([
            $pool->probeVideo($job, VideoSourceInput::file('/media/film.mkv'), 1),
            $pool->probeCopyKeyframes($job, VideoSourceInput::file('/media/film.mkv'), 0, 1),
            $pool->probePublishedPresentation($job, '/cache/output/manifest.mpd', 1),
        ] as $key) {
            $pool->readResult($key);
        }

        self::assertCount(3, $submitted);
        $library = ['-format_whitelist', 'mov,matroska,avi,asf', '-protocol_whitelist', 'file', '-i', '/media/film.mkv'];
        self::assertSame($library, array_slice($submitted[0], -6));
        $input = array_search('-i', $submitted[1], true);
        self::assertSame($library, array_slice($submitted[1], $input - 4, 6));
        self::assertSame(
            ['-format_whitelist', 'dash,mov', '-protocol_whitelist', 'file', '-i', '/cache/output/manifest.mpd'],
            array_slice($submitted[2], -6),
        );
    }

    public function testTheCopyKeyframeListingStreamCopiesTheSelectedVideoAndDropsEveryNonKeyPacket(): void
    {
        $submitted = [];
        $timeouts = [];
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $argv, float $timeout) use (&$submitted, &$timeouts): NativeExecutionHandle {
            $submitted[] = $argv;
            $timeouts[] = $timeout;
            return new NativeExecutionHandle(str_repeat('a', 64), count($submitted));
        });
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => '']);
        $client->method('release')->willReturn(true);
        $pool = new TranscodeProcessPool($client, new NullLogger(), new JsonEncoder(), new DeploymentProfile(), '/opt/ffprobe', '/opt/ffmpeg');
        $job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), '/cache', Uuid::generate());

        $pool->readResult($pool->probeCopyKeyframes($job, VideoSourceInput::file('/media/film.mkv'), 3, 1));

        self::assertSame([[
            '/opt/ffmpeg', '-nostdin', '-loglevel', 'error', '-nostats', '-threads', '1', '-copyts',
            '-format_whitelist', 'mov,matroska,avi,asf', '-protocol_whitelist', 'file', '-i', '/media/film.mkv',
            '-map', '0:3', '-c', 'copy', '-bsf:v', 'noise=drop=not(key)', '-f', 'framecrc', '-',
        ]], $submitted);
        self::assertSame([3600.0], $timeouts);
    }

    public function testEveryHelperThatOpensADiscSourceOpensItsSelectedTitleUnderConfinement(): void
    {
        $submitted = [];
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $argv) use (&$submitted): NativeExecutionHandle {
            $submitted[] = $argv;
            return new NativeExecutionHandle(str_repeat('a', 64), count($submitted));
        });
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => '{}']);
        $client->method('release')->willReturn(true);
        $pool = new TranscodeProcessPool($client, new NullLogger(), new JsonEncoder(), new DeploymentProfile());
        $job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), '/cache', Uuid::generate());
        $output = sys_get_temp_dir() . '/baander-disc-helper-' . bin2hex(random_bytes(6));
        $dvd = VideoSourceInput::disc('/media/Heat/VIDEO_TS', new DiscTitle(DiscFormat::Dvd, 2));
        $bluray = VideoSourceInput::disc('/media/Heat', new DiscTitle(DiscFormat::Bluray, 801));

        try {
            foreach ([
                $pool->probeVideo($job, $dvd, 1),
                $pool->probeVideoPackets($job, $dvd, 0, 1, 12.0, 18.0),
                $pool->probeCopyKeyframes($job, $bluray, 0, 1),
                $pool->extractSubtitles($job, $bluray, 3, $output . '/full.vtt', 1),
            ] as $key) {
                $pool->readResult($key);
            }
        } finally {
            @rmdir($output);
        }

        $dvdClause = ['-format_whitelist', 'dvdvideo,mpeg', '-protocol_whitelist', 'file', '-f', 'dvdvideo', '-title', '2', '-i', '/media/Heat/VIDEO_TS'];
        $blurayClause = ['-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '801', '-i', 'bluray:/media/Heat'];
        self::assertCount(4, $submitted);
        self::assertSame($dvdClause, array_slice($submitted[0], -10));
        self::assertSame($dvdClause, array_slice($submitted[1], -10));
        $input = array_search('-i', $submitted[2], true);
        self::assertSame($blurayClause, array_slice($submitted[2], $input - 6, 8));
        $input = array_search('-i', $submitted[3], true);
        self::assertSame($blurayClause, array_slice($submitted[3], $input - 6, 8));
        $launcher = [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine'];
        self::assertSame([...$launcher, '--read', '/media/Heat/VIDEO_TS', '--', '/usr/bin/ffprobe'], array_slice($submitted[0], 0, 6));
        self::assertSame([...$launcher, '--read', '/media/Heat/VIDEO_TS', '--', '/usr/bin/ffprobe'], array_slice($submitted[1], 0, 6));
        self::assertSame([...$launcher, '--read', '/media/Heat', '--', '/usr/bin/ffmpeg'], array_slice($submitted[2], 0, 6));
        self::assertSame([...$launcher, '--read', '/media/Heat', '--write', $output, '--', '/usr/bin/ffmpeg'], array_slice($submitted[3], 0, 8));
    }

    /** A Blu-ray entry point's keyframe is listed alone, read from its byte offset under confinement. */
    public function testTheEntryPointKeyframeIsReadFromItsOffset(): void
    {
        $submitted = [];
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $argv, float $timeout) use (&$submitted): NativeExecutionHandle {
            $submitted[] = [$argv, $timeout];
            return new NativeExecutionHandle(str_repeat('a', 64), count($submitted));
        });
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => "#tb 0: 1/90000\n0, 58774770, 58774770, 0, 61440, 0x1\n"]);
        $client->method('release')->willReturn(true);
        $pool = new TranscodeProcessPool($client, new NullLogger(), new JsonEncoder(), new DeploymentProfile());
        $job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), '/cache', Uuid::generate());
        $bluray = VideoSourceInput::disc('/media/Heat', new DiscTitle(DiscFormat::Bluray, 801), [], [['offset' => 768, 'start' => 0.0], ['offset' => 178007424, 'start' => 53.05]], 1.0);

        $result = $pool->readResult($pool->probeCopyEntryKeyframe($job, $bluray, 0, 3, 178007424));

        self::assertSame([['key_frame' => 1, 'best_effort_timestamp_time' => 653.053]], CopySourceTiming::keyframes((string) ($result['data'] ?? '')));
        self::assertSame([
            NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/media/Heat', '--',
            '/usr/bin/ffmpeg', '-nostdin', '-loglevel', 'error', '-nostats', '-threads', '1', '-copyts', '-skip_initial_bytes', '178007424',
            '-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '801', '-i', 'bluray:/media/Heat',
            '-map', '0:0', '-c', 'copy', '-bsf:v', 'noise=drop=not(key)', '-frames:v', '1', '-f', 'framecrc', '-',
        ], $submitted[0][0]);
        self::assertSame(30.0, $submitted[0][1]);
    }

    public function testAHelperStoppedAtTheOutputBoundReportsTheReasonAfterItsErrorTail(): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('a', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 137, 'stdout' => '',
            'stderr' => "[h264 @ 0x1] warning\n", 'error' => 'Native output byte limit exceeded.']);
        $client->method('release')->willReturn(true);
        $pool = new TranscodeProcessPool($client, new NullLogger(), new JsonEncoder(), new DeploymentProfile());
        $job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), '/cache', Uuid::generate());

        self::assertSame(
            ['status' => 'error', 'data' => "[h264 @ 0x1] warning\nNative output byte limit exceeded."],
            $pool->readResult($pool->probeCopyKeyframes($job, VideoSourceInput::file('/media/film.mkv'), 0, 1)),
        );
    }

    public function testShutdownDiscardsQueuedHelpersWithoutLaunchingThem(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::once())->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('a', 64), 1));
        $client->expects(self::once())->method('signal')->willReturn(['state' => 'exited']);
        $client->method('inspect')->willReturn(['state' => 'exited', 'stdout' => '', 'stderr' => '', 'exitCode' => 0, 'cpuSeconds' => 0.0]);
        $client->expects(self::once())->method('release')->willReturn(true);
        $pool = new TranscodeProcessPool($client, new NullLogger(), new JsonEncoder(), new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2));
        $job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), '/cache', Uuid::generate());
        $pool->probeVideo($job, VideoSourceInput::file('/media/first.mkv'), 1);
        $pool->probeVideo($job, VideoSourceInput::file('/media/second.mkv'), 2);
        $pool->shutdown();
    }
}
