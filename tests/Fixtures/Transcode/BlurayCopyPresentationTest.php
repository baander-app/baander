<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Tests\Support\NativeExecutionFixture;
use App\Tests\Support\StubAacImplementationProbe;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\TranscodeExecutionClaim;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\SegmentAvailabilityInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\TranscodeStatus;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Swoole\LoopLockRenewalTimerInterface;
use App\Transcode\Infrastructure\Swoole\NativeProcessSpawner;
use App\Transcode\Infrastructure\Swoole\TranscodeProcessPool;
use App\Transcode\Infrastructure\Swoole\TranscodeSessionSubscriber;
use App\Transcode\Infrastructure\Swoole\TranscodeStreamManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * Copies the feature of the synthetic HDMV disc (tests/Fixtures/DiscMenus/bluray) through the worker's
 * real copy path: the confined `bluray:` probe, keyframe listing or entry point keyframe, and copy, with
 * the title's AC-3 converted to AAC. The feature, playlist 1, is a 12.012 s H.264 test pattern whose
 * marker box is red before 4 s, green from 4 s and blue from 8 s, with a keyframe every 1.001 s on a
 * clock from 600 s. No suite holds it: it runs by hand in the worker image, whose FFmpeg opens
 * `bluray:` inputs under the disc runtime's confinement launcher, with BAANDER_BLURAY_FIXTURES naming
 * a generated fixture set, as the fixtures' README shows. The entry points come from the disc
 * reader at BAANDER_DISC_PROBE, the worker image's by default.
 */
final class BlurayCopyPresentationTest extends TestCase
{
    private const string MARKER_CROP = 'crop=1:1:160:110,format=rgb24';

    /** @return iterable<string, array{string, bool}> */
    public static function backups(): iterable
    {
        yield 'folder' => ['hdmv', false];
        yield 'image' => ['hdmv.iso', false];
        yield 'folder entered at entry points' => ['hdmv', true];
        yield 'image entered at entry points' => ['hdmv.iso', true];
    }

    #[DataProvider('backups')]
    public function testACopyOfTheFeaturePlaysFromItsStartAndAfterASeek(string $backup, bool $entryPoints): void
    {
        $fixtures = getenv('BAANDER_BLURAY_FIXTURES');
        if (!is_string($fixtures) || $fixtures === '' || !is_executable(NativeMediaCommand::CONFINEMENT_LAUNCHER)) {
            self::markTestSkipped('Needs BAANDER_BLURAY_FIXTURES and the disc runtime of the worker image.');
        }
        $path = rtrim($fixtures, '/') . '/' . $backup;
        self::assertFileExists($path);
        [$points, $keyframeGap] = $entryPoints ? self::entryPoints(rtrim($fixtures, '/'), $backup) : [[], null];
        $root = sys_get_temp_dir() . '/baander-bluray-copy-' . (random_bytes(8) |> bin2hex(...));
        mkdir($root, 0700);
        $native = null;
        try {
            $profile = new DeploymentProfile(videoEncoderSlots: 1);
            $native = new NativeExecutionFixture('baander.app:test', str_repeat('c', 32), profile: $profile);
            $title = new DiscTitle(DiscFormat::Bluray, 1);
            $video = Video::create($path, 'disc:' . Uuid::generate()->toString() . ':' . $title->key());
            $selection = new PresentationSelection('copy', str_repeat('e', 64), 0, 1, 'mp4');
            $job = TranscodeJob::createCopy($video->getId(), $root . '/cache', Uuid::generate(), $selection, 1920, 1080);
            $session = TranscodeSession::create($job->getOwnerUserId(), $job->getId(), $video->getId(), AudioProfile::streamingStereo());
            $source = new VideoSourceMetadata(
                videoId: $video->getId(),
                publicId: $video->getPublicId()->toString(),
                filePath: $path,
                filename: $backup,
                size: 0,
                mimeType: 'application/octet-stream',
                hash: str_repeat('e', 64),
                containerFormat: 'mpegts',
                videoCodec: 'h264',
                videoStreamIndex: 0,
                audioStreams: [['streamIndex' => 1, 'codec' => 'ac3', 'channels' => 2, 'isDefault' => true]],
                width: 1920,
                height: 1080,
                framerate: 23.976,
                duration: 12.012,
                discTitle: $title,
                entryPoints: $points,
                keyframeGap: $keyframeGap,
            );
            $videos = $this->createStub(VideoPortInterface::class);
            $videos->method('findByUuid')->willReturn($video);
            $videos->method('getSourceMetadata')->willReturn($source);
            $jobs = $this->createStub(TranscodeJobPortInterface::class);
            $jobs->method('findByUuid')->willReturnCallback(static function () use (&$job): TranscodeJob { return TranscodeJob::reconstitute(clone $job->getState()); });
            $jobs->method('save')->willReturnCallback(static function (TranscodeJob $saved) use (&$job): void { $job = $saved; });
            $sessions = $this->createStub(TranscodeSessionPortInterface::class);
            $sessions->method('findByUuid')->willReturn($session);
            $claim = $this->claim($job, $session, $selection, 1, 0.0);
            $outcomes = [];
            $errors = [];
            // A seek through the fixture's bluray: input outlasts the 15 s lease, so the renewal timer runs on each claim read.
            $timer = new class implements LoopLockRenewalTimerInterface {
                public ?\Closure $renewal = null;

                public function tick(int $intervalMs, \Closure $callback): int
                {
                    $this->renewal = $callback;

                    return 1;
                }

                public function clear(int $id): void
                {
                    $this->renewal = null;
                }
            };
            $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
            $ownership->method('refresh')->willReturnCallback(static function () use (&$claim, $timer): TranscodeExecutionClaim {
                ($timer->renewal)?->__invoke();

                return $claim;
            });
            $ownership->method('renew')->willReturn(true);
            $ownership->method('release')->willReturn(true);
            $ownership->method('withOwnership')->willReturnCallback(static function (TranscodeExecutionClaim $attempt, callable $operation): bool { $operation(); return true; });
            $ownership->method('observe')->willReturnCallback(static function (TranscodeExecutionClaim $attempt, string $outcome, ?string $directory = null, ?string $error = null) use (&$outcomes, &$errors): bool {
                $outcomes[] = $outcome;
                $errors[] = $error;
                return true;
            });
            $storage = new TranscodeFileStorage(new SegmentFileResolver($root . '/cache'));
            $encoder = static fn() => throw new \LogicException('A copy must not resolve an encoder');
            $logger = new NullLogger();
            $manager = new TranscodeStreamManager($this->createStub(SegmentAvailabilityInterface::class), $storage, $encoder, $logger, new NativeProcessSpawner($native->client));
            $worker = new TranscodeSessionSubscriber(new MediaExecutionPolicy($profile), $jobs, $sessions, $storage,
                new TranscodeProcessPool($native->client, $logger, new JsonEncoder(), new DeploymentProfile()), $encoder, $videos, $logger, $ownership, $ownership, $manager,
                new StubAacImplementationProbe(), $timer);

            $worker->run($claim, static fn(): bool => false);

            self::assertSame(TranscodeStatus::Completed, $job->getStatus(), json_encode([$outcomes, $errors, $job->getFailReason()]));
            self::assertSame('complete', array_last($outcomes));
            $directory = $job->getOutputDirectory();
            $presentation = new PublishedPresentationReader()->read($directory);
            self::assertNotNull($presentation);
            self::assertTrue($presentation->complete);
            self::assertNotNull($presentation->track(MediaTrack::Audio));
            $metadata = json_decode(file_get_contents($directory . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertEqualsWithDelta(12.012, $metadata['duration'], 0.000001);
            self::assertSame([0, 'copy', 'aac', 2], [$metadata['startTime'], $metadata['videoEncoder'], $metadata['audioCodec'], $metadata['audioChannels']]);
            $manifest = $directory . '/manifest.mpd';
            self::assertSame([['video', 'h264', null], ['audio', 'aac', 2]], $this->streams($manifest));
            $original = $this->frameHashes('bluray:' . $path);
            self::assertCount(288, $original);
            self::assertSame($original, $this->frameHashes($manifest), 'The copy decodes to the source frames');
            self::assertSame([[255, 0, 0], [0, 255, 0], [0, 0, 255]], array_map(fn(float $time): array => $this->marker($manifest, $time), [0.0, 4.5, 8.5]));
            self::assertGreaterThan(11.9, $this->audioSeconds($manifest));

            $claim = $this->claim($job, $session, $selection, 2, 8.5);
            $outcomes = [];
            $worker->run($claim, static fn(): bool => false);

            self::assertSame('complete', array_last($outcomes), json_encode([$outcomes, $errors]));
            $directory = $job->getOutputDirectory();
            $metadata = json_decode(file_get_contents($directory . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
            // Without entry points the seek starts one GOP before the cursor's keyframe at 8.008 s; with
            // them, at the reader's entry point a second or more before the cursor, the keyframe at 4.004 s.
            $keyframe = $entryPoints ? 4 : 7;
            self::assertEqualsWithDelta($keyframe * 1.001, $metadata['startTime'], 0.000001);
            $manifest = $directory . '/manifest.mpd';
            self::assertSame(array_slice($original, $keyframe * 24), $this->frameHashes($manifest), 'The seek copies the source from the boundary keyframe');
            self::assertSame([[0, 255, 0], [0, 0, 255]], array_map(fn(float $time): array => $this->marker($manifest, $time), [0.0, 8.5 - $metadata['startTime']]));
            self::assertGreaterThan(12.0 - $metadata['startTime'] - 0.1, $this->audioSeconds($manifest));
        } finally {
            $native?->close();
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    /**
     * The feature's entry points and keyframe gap as the disc reader lists them.
     *
     * @return array{list<array{offset: int, start: float}>, float}
     */
    public static function entryPoints(string $root, string $backup): array
    {
        $executable = getenv('BAANDER_DISC_PROBE') ?: '/usr/bin/baander-disc-probe';
        $probe = new Process([$executable, 'bluray', $root, $backup]);
        $probe->mustRun();
        $titles = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR)['titles'];
        $feature = array_values(array_filter($titles, static fn(array $title): bool => $title['number'] === 1))[0];
        if (($feature['entryPoints'] ?? []) === []) {
            self::markTestSkipped('The disc reader at ' . $executable . ' lists no Blu-ray entry points.');
        }
        $points = array_map(static fn(array $point): array => ['offset' => $point['offset'], 'start' => (float) $point['start']], $feature['entryPoints']);

        return [$points, (float) $feature['keyframeGap']];
    }

    private function claim(TranscodeJob $job, TranscodeSession $session, PresentationSelection $selection, int $generation, float $position): TranscodeExecutionClaim
    {
        return new TranscodeExecutionClaim(new TranscodeRuntimeSnapshot($job->getId(), $session->getId(), Uuid::generate()->toString(),
            new DesiredTranscodeState(AudioProfile::streamingStereo(), position: $position, presentationSelection: $selection, aacImplementation: AacImplementation::Ffmpeg),
            $generation, 0, $generation, 'pending', null, null, true),
            new MediaWorkerIdentity('baander.app:test', str_repeat('c', 32), 'media-bluray-0', 1), str_repeat('d', 64));
    }

    /** @return list<array{string, string, ?int}> each stream's type, codec and channels */
    private function streams(string $manifest): array
    {
        $probe = new Process(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type,codec_name,channels', '-of', 'json', $manifest]);
        $probe->mustRun();

        return array_map(
            static fn(array $stream): array => [$stream['codec_type'], $stream['codec_name'], $stream['channels'] ?? null],
            json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR)['streams'],
        );
    }

    /**
     * The MD5 of each decoded video frame in presentation order. The copy turns the transport stream's
     * Annex B start codes into MP4 length prefixes, so its packets differ from the source's while the
     * frames they decode to do not.
     *
     * @return list<string>
     */
    private function frameHashes(string $input): array
    {
        $title = str_starts_with($input, 'bluray:') ? ['-playlist', '1'] : [];
        $decode = new Process(['/usr/bin/ffmpeg', '-v', 'error', ...$title, '-i', $input, '-map', '0:v:0', '-f', 'framemd5', '-']);
        $decode->setTimeout(120);
        $decode->mustRun();
        $hashes = [];
        foreach (explode("\n", $decode->getOutput()) as $line) {
            if (preg_match('/,\s*([0-9a-f]{32})$/D', trim($line), $match) === 1 && !str_starts_with($line, '#')) {
                $hashes[] = $match[1];
            }
        }

        return $hashes;
    }

    /**
     * The marker pixel of the frame shown at a time, rounded to the nearest of 0 and 255.
     *
     * @return list<int>
     */
    private function marker(string $manifest, float $time): array
    {
        $decode = new Process(['/usr/bin/ffmpeg', '-v', 'error', '-ss', sprintf('%.3f', $time), '-i', $manifest, '-map', '0:v:0',
            '-frames:v', '1', '-vf', self::MARKER_CROP, '-f', 'rawvideo', '-']);
        $decode->mustRun();

        return array_map(static fn(int $value): int => $value > 127 ? 255 : 0, array_values(unpack('C3', $decode->getOutput()) ?: []));
    }

    private function audioSeconds(string $manifest): float
    {
        $decode = new Process(['/usr/bin/ffmpeg', '-v', 'error', '-i', $manifest, '-map', '0:a:0', '-f', 's16le', '-ac', '1', '-ar', '1000', '-']);
        $decode->mustRun();

        return strlen($decode->getOutput()) / 2 / 1000;
    }
}
