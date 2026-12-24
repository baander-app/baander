<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Application\Exception\MediaEncodingProhibitedException;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\HardwareCapabilitiesProber;
use App\Transcode\Infrastructure\FFmpeg\HardwareEncoderUnavailable;
use App\Transcode\Infrastructure\FFmpeg\InvalidBitrateMultiplier;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\SoftwareEncoderUnavailable;
use App\Transcode\Infrastructure\Worker\MediaWorkerFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \App\Transcode\Infrastructure\FFmpeg\HardwareCapabilitiesProber
 *
 * Uses a TestableHardwareCapabilitiesProber that intercepts exec() calls
 * to validate probe logic paths without requiring FFmpeg on the system.
 */
final class HardwareCapabilitiesProberTest extends TestCase
{
    private LoggerInterface&Stub $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
    }

    public function testRemuxNeverRunsStartupEncoderQualification(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::never())->method('submit');
        ProcessExecutor::configureNativeExecution($client);
        $policy = new MediaExecutionPolicy(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2));
        $prober = new HardwareCapabilitiesProber($policy, $this->logger);
        $this->expectException(MediaEncodingProhibitedException::class);
        $this->expectExceptionMessage('Audio and video encoding is unavailable in a remux deployment.');
        $prober->probeForWorker();
    }

    public function testRemoteStartupQualifiesSoftwareInsteadOfConfiguredHardware(): void
    {
        $client = new ScriptedNativeExecution();
        ProcessExecutor::configureNativeExecution($client);
        $prober = new HardwareCapabilitiesProber(new MediaExecutionPolicy(new DeploymentProfile()), $this->logger, preferredEncoder: 'hevc_nvenc');
        $profile = $prober->probeForWorker();
        self::assertSame('libx265', $profile->encoder);
        self::assertFalse($profile->isHardware());
        self::assertSame($profile, $prober->probeForWorker());
        self::assertSame(['libx265'], $client->encoders());
        self::assertCount(2, $client->submitted, 'the clip encode and its decode; a software encoder runs no frame trials');
    }

    /** @param array{string, ?string, ?string} $rateControl */
    #[DataProvider('softwareEncoders')]
    public function testRemoteStartupQualifiesTheNamedSoftwareEncoderByTheClipsRoundTrip(string $encoder, array $rateControl): void
    {
        $directory = self::temporaryDirectory();
        $client = new ScriptedNativeExecution();
        ProcessExecutor::configureNativeExecution($client);
        try {
            $prober = new HardwareCapabilitiesProber(new MediaExecutionPolicy(new DeploymentProfile()), $this->logger, preferredEncoder: $encoder,
                qualificationDirectory: $directory);

            self::assertSame($encoder, $prober->probeForWorker()->encoder);
            self::assertCount(2, $client->submitted);
            [$encode, $timeout] = $client->submitted[0];
            self::assertSame(30.0, $timeout);
            self::assertSame($encoder, self::option($encode, '-c:v'));
            self::assertNotContains('-init_hw_device', $encode);
            self::assertNotContains('format=nv12,hwupload', $encode);
            self::assertContains('testsrc2=s=640x360:r=30:d=1', $encode);
            self::assertSame($encoder === 'libvvenc' ? 'yuv420p10le' : 'yuv420p', self::option($encode, '-pix_fmt'));
            if ($encoder === 'libvvenc') {
                self::assertSame('vvc1', self::option($encode, '-tag:v'));
            }
            self::assertSame($rateControl, [self::option($encode, '-b:v'), self::option($encode, '-maxrate'), self::option($encode, '-bufsize')]);
            self::assertSame(['-f', 'dash'], array_slice($encode, (int) array_search('dash', $encode, true) - 1, 2), 'the DASH muxer writes the clip');

            [$decode] = $client->submitted[1];
            self::assertSame(end($encode), self::option($decode, '-i'));
            self::assertSame('[0:v][1:v]psnr=shortest=1:stats_file=-', self::option($decode, '-lavfi'));
            self::assertSame([], glob($directory . '/*'), 'the clip and its directory are removed');
        } finally {
            self::removeDirectory($directory);
        }
    }

    /** @return iterable<string, array{string, array{string, ?string, ?string}}> */
    public static function softwareEncoders(): iterable
    {
        yield 'libx265' => ['libx265', ['800000', '1200000', '1600000']];
        yield 'libx264' => ['libx264', ['800000', '1200000', '1600000']];
        yield 'libsvtav1 at the average rate alone' => ['libsvtav1', ['800000', null, null]];
        yield 'libvvenc' => ['libvvenc', ['800000', '1200000', '1600000']];
    }

    public function testRemoteStartupRefusesASoftwareEncoderWhoseClipDoesNotEncodeWithItsReason(): void
    {
        // SVT-AV1 4.0.1 under FFmpeg 8.1, abridged: the library's own error comes first, FFmpeg's follow.
        $client = new ScriptedNativeExecution(encodeExitCode: 234, encodeError: "Svt[info]: SVT [version]:\tSVT-AV1 Encoder Lib v4.0.1\n"
            . "Svt[error]: Max Bitrate only supported with CRF mode\n"
            . "[libsvtav1 @ 0x1] [error] Error setting encoder parameters: bad parameter (0x80001005)\n"
            . "[vost#0:0/libsvtav1 @ 0x2] [enc:libsvtav1 @ 0x3] [error] Could not open encoder before EOF\n"
            . "[out#0/dash @ 0x4] [error] Nothing was written into output file, because at least one of its streams received no packets.\n");
        ProcessExecutor::configureNativeExecution($client);
        $prober = new HardwareCapabilitiesProber(new MediaExecutionPolicy(new DeploymentProfile()), $this->logger, preferredEncoder: 'libsvtav1');
        try {
            $prober->probeForWorker();
            self::fail('Startup accepted a software encoder whose clip did not encode.');
        } catch (SoftwareEncoderUnavailable $error) {
            self::assertSame(['libsvtav1'], $client->encoders(), 'the named software encoder gets no substitute');
            self::assertSame('The software encoder libsvtav1 did not qualify: Svt[error]: Max Bitrate only supported with CRF mode', $error->getMessage());
            self::assertSame('level+error', self::option($client->submitted[0][0], '-loglevel'), 'FFmpeg marks each error line with its level');
            self::assertSame(['reason' => 'software_encoder_unavailable', 'encoder' => 'libsvtav1', 'detail' => $error->getMessage()], MediaWorkerFailure::reason($error));
        }
    }

    public function testRemoteStartupRefusesASoftwareEncoderWhoseClipDoesNotDecodeToItsFrames(): void
    {
        ProcessExecutor::configureNativeExecution(new ScriptedNativeExecution(decodes: ['libx264' => ScriptedNativeExecution::decodedClip(frames: 29)]));

        $this->expectException(SoftwareEncoderUnavailable::class);
        $this->expectExceptionMessage('The software encoder libx264 did not qualify: The decoded clip does not match its source: 29 of 30 frames decoded.');
        (new HardwareCapabilitiesProber(new MediaExecutionPolicy(new DeploymentProfile()), $this->logger, preferredEncoder: 'libx264'))->probeForWorker();
    }

    public function testRemoteStartupQualifiesTheConfiguredHardwareEncoderOnItsDevice(): void
    {
        $directory = self::temporaryDirectory();
        $client = new ScriptedNativeExecution();
        ProcessExecutor::configureNativeExecution($client);
        try {
            $profile = $this->configuredProber('vaapi', '/dev/dri/renderD129', qualificationDirectory: $directory)->probeForWorker();

            self::assertCount(10, $client->submitted, 'the clip encode, its decode, five trial frames and three upright ones');
            [$encode, $timeout] = $client->submitted[0];
            self::assertSame(30.0, $timeout);
            self::assertContains('hevc_vaapi', $encode);
            self::assertContains('vaapi=vaapi_0:/dev/dri/renderD129', $encode);
            self::assertContains('format=nv12,hwupload', $encode);
            self::assertNotContains('libx265', $encode);
            // Hardware encoders refuse frames below their minimum size; RDNA4 HEVC needs 384 pixels across.
            self::assertContains('testsrc2=s=640x360:r=30:d=1', $encode);
            self::assertSame('hvc1', self::option($encode, '-tag:v'), 'the clip carries the sample entry a stream publishes');
            self::assertSame(['800000', '1200000', '1600000'], [self::option($encode, '-b:v'), self::option($encode, '-maxrate'), self::option($encode, '-bufsize')]);
            self::assertSame(['-f', 'dash'], array_slice($encode, (int) array_search('dash', $encode, true) - 1, 2), 'the DASH muxer writes the clip');
            $manifest = end($encode);
            self::assertStringStartsWith($directory . '/', $manifest);
            self::assertStringEndsWith('/manifest.mpd', $manifest);

            [$decode, $timeout] = $client->submitted[1];
            self::assertSame(30.0, $timeout);
            self::assertNotContains('-init_hw_device', $decode, 'the clip decodes in software');
            self::assertSame($manifest, self::option($decode, '-i'));
            self::assertSame('dash,mov', self::option($decode, '-format_whitelist'));
            self::assertContains('testsrc2=s=640x360:r=30:d=1', $decode);
            self::assertSame('[0:v][1:v]psnr=shortest=1:stats_file=-', self::option($decode, '-lavfi'));
            self::assertSame([], glob($directory . '/*'), 'the clip and its directory are removed');

            foreach (array_slice($client->submitted, 2) as [$trial, $timeout]) {
                self::assertSame(10.0, $timeout);
                self::assertContains('vaapi=vaapi_0:/dev/dri/renderD129', $trial, 'a trial encodes on the configured device');
                self::assertSame('1', self::option($trial, '-frames:v'));
            }
            self::assertSame([12288, 6912], $profile->maxFrame);
            self::assertSame([6912, 12288], $profile->maxUprightFrame);

            self::assertSame(HardwareAccelerator::Vaapi, $profile->accelerator);
            self::assertSame('hevc_vaapi', $profile->encoder);
            self::assertSame('/dev/dri/renderD129', $profile->hwaccelDevice);
            self::assertSame(['-hwaccel', 'vaapi', '-hwaccel_device', '/dev/dri/renderD129', '-hwaccel_output_format', 'vaapi'], FFmpegArguments::input($profile));
        } finally {
            self::removeDirectory($directory);
        }
    }

    public function testConfiguredHardwareFallsBackToH264WhenTheHevcClipDoesNotDecodeToItsFrames(): void
    {
        $client = new ScriptedNativeExecution(decodes: ['hevc_vaapi' => ScriptedNativeExecution::decodedClip(psnr: 5.3, errors: 3)]);
        ProcessExecutor::configureNativeExecution($client);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Encoder failed qualification', self::callback(static fn (array $context): bool => $context['encoder'] === 'hevc_vaapi'
            && str_contains($context['reason'], 'the decoder reported 3 errors, first: [hevc @ 0x1] [error] The cu_qp_delta -42 is outside the valid range [-26, 25].')
            && str_contains($context['reason'], 'the lowest frame PSNR against the source is 5.3 dB, below 25 dB')));
        $logger->expects(self::atLeastOnce())->method('info')->willReturnCallback(static function (string $message, array $context): void {
            if ($message === 'Using configured hardware encoder') {
                self::assertSame(['h264_vaapi', ['hevc_vaapi']], [$context['encoder'], $context['rejected']]);
            }
        });
        $deployment = new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12, hardware: new HardwareEncoder('vaapi', '/dev/dri/renderD128'));
        $profile = (new HardwareCapabilitiesProber(new MediaExecutionPolicy($deployment), $logger, deploymentProfile: $deployment))->probeForWorker();

        self::assertSame('h264_vaapi', $profile->encoder);
        self::assertSame('/dev/dri/renderD128', $profile->hwaccelDevice);
        self::assertSame(['hevc_vaapi', 'h264_vaapi'], $client->encoders());
    }

    public function testConfiguredH264EncoderSettingSelectsTheAcceleratorsH264Encoder(): void
    {
        $client = new ScriptedNativeExecution();
        ProcessExecutor::configureNativeExecution($client);

        self::assertSame('h264_vaapi', $this->configuredProber('vaapi', '/dev/dri/renderD128', 'h264_vaapi')->probeForWorker()->encoder);
        self::assertSame(['h264_vaapi'], $client->encoders());
    }

    public function testAnEncoderSettingThatNamesTheHevcEncoderGetsNoSubstitute(): void
    {
        ProcessExecutor::configureNativeExecution(new ScriptedNativeExecution(decodes: ['hevc_vaapi' => ScriptedNativeExecution::decodedClip(psnr: 5.3)]));

        $this->expectException(HardwareEncoderUnavailable::class);
        $this->expectExceptionMessage('The configured hardware encoder hevc_vaapi on /dev/dri/renderD128 did not qualify: hevc_vaapi: The decoded clip does not match its source: the lowest frame PSNR against the source is 5.3 dB, below 25 dB.');
        $this->configuredProber('vaapi', '/dev/dri/renderD128', 'hevc_vaapi')->probeForWorker();
    }

    public function testConfiguredNvencOpensNoDevice(): void
    {
        $client = new ScriptedNativeExecution();
        ProcessExecutor::configureNativeExecution($client);

        $profile = $this->configuredProber('nvenc', null)->probeForWorker();
        self::assertSame(HardwareAccelerator::Nvenc, $profile->accelerator);
        self::assertSame('', $profile->hwaccelDevice);
        self::assertSame('hevc_nvenc', $client->encoders()[0]);
        foreach ($client->submitted as [$argv]) {
            self::assertNotContains('-init_hw_device', $argv);
        }
    }

    public function testConfiguredHardwareThatFailsToInitializeStopsStartupWithANamedReason(): void
    {
        $client = new ScriptedNativeExecution(encodeExitCode: 187,
            encodeError: "ffmpeg version 7.1\n[AVHWDeviceContext @ 0x1] No VA display found for device /dev/dri/renderD128.\nDevice creation failed: -22.\nFailed to set value 'vaapi=vaapi_0:/dev/dri/renderD128' for option 'init_hw_device': Invalid argument\n");
        ProcessExecutor::configureNativeExecution($client);
        $prober = $this->configuredProber('vaapi', '/dev/dri/renderD128');
        try {
            $prober->probeForWorker();
            self::fail('Startup encoded in software after the configured hardware failed.');
        } catch (HardwareEncoderUnavailable $error) {
            self::assertSame(['hevc_vaapi', '/dev/dri/renderD128'], [$error->encoder, $error->device]);
            self::assertSame(['hevc_vaapi', 'h264_vaapi'], $client->encoders(), 'each of the accelerator\'s encoders is tried');
            self::assertStringContainsString('The configured hardware encoder hevc_vaapi on /dev/dri/renderD128 did not qualify: hevc_vaapi: ', $error->getMessage());
            self::assertStringContainsString('; h264_vaapi: ', $error->getMessage());
            self::assertStringContainsString('No VA display found for device /dev/dri/renderD128', $error->getMessage());
            self::assertSame([
                'reason' => 'hardware_encoder_unavailable', 'encoder' => 'hevc_vaapi', 'device' => '/dev/dri/renderD128', 'detail' => $error->getMessage(),
            ], MediaWorkerFailure::reason($error));
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('have not been probed');
        $prober->getProfile();
    }

    /** @param list<string> $expectedFindings */
    #[DataProvider('decodedClips')]
    public function testAHardwareEncoderQualifiesOnlyWhenItsClipDecodesToTheClipsFrames(string $decode, int $exitCode, array $expectedFindings): void
    {
        $rejections = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$rejections): void {
            if ($message === 'Encoder failed qualification') {
                $rejections[] = $context;
            }
        });
        // Every encode succeeds but the frame trials, and the fallback's clip decodes intact.
        $prober = TestableHardwareCapabilitiesProber::createWithCallback(logger: $logger, preferredEncoder: 'hevc_vaapi', hwAccelDevice: '/dev/dri/renderD128',
            callback: static fn (string $cmd): ExecResult => new ExecResult('', str_contains($cmd, '-frames:v 1') ? 1 : 0));
        $prober->decodes = ['hevc_vaapi' => new ExecResult($decode, $exitCode)];

        self::assertSame($expectedFindings === [] ? 'hevc_vaapi' : 'libx265', $prober->probeForWorker()->encoder);
        self::assertCount($expectedFindings === [] ? 0 : 1, $rejections);
        foreach ($expectedFindings as $finding) {
            self::assertStringContainsString($finding, $rejections[0]['reason']);
        }
    }

    /** @return iterable<string, array{string, int, list<string>}> */
    public static function decodedClips(): iterable
    {
        yield 'every frame matches' => [ScriptedNativeExecution::decodedClip(), 0, []];
        yield 'every frame is identical' => [ScriptedNativeExecution::decodedClip(psnr: INF), 0, []];
        yield 'every frame at the bound' => [ScriptedNativeExecution::decodedClip(psnr: 25.0), 0, []];
        yield 'a frame below the bound' => [ScriptedNativeExecution::decodedClip(lowFrame: 24.9), 0, ['the lowest frame PSNR against the source is 24.9 dB, below 25 dB']];
        yield 'the decoder reports an error' => [ScriptedNativeExecution::decodedClip(errors: 1), 0, ['the decoder reported 1 errors, first: [hevc @ 0x1] [error] The cu_qp_delta -42']];
        yield 'a frame is missing' => [ScriptedNativeExecution::decodedClip(frames: 29), 0, ['29 of 30 frames decoded']];
        yield 'nothing decoded' => ['', 0, ['0 of 30 frames decoded']];
        yield 'the decode fails' => ["[in#0 @ 0x1] [error] Error opening input: Invalid data found when processing input\n", 1, ['The clip did not decode: [in#0 @ 0x1] [error] Error opening input']];
    }

    public function testOtherStartupFailuresNameNoReason(): void
    {
        self::assertSame([], MediaWorkerFailure::reason(new \RuntimeException('postgresql://credential:private-secret@baander.app')));
    }

    //
    // Explicit encoder configuration
    //

    public function testExplicitSoftwareEncoderReturnsSoftwareProfile(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(
            logger: $this->logger,
            preferredEncoder: 'libx265',
            execResults: [new ExecResult('', 0)],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::None, $profile->accelerator);
        $this->assertSame('libx265', $profile->encoder);
        $this->assertFalse($profile->isHardware());
        self::assertSame([30], $prober->timeouts(), 'the clip encode; its decode follows');
    }

    public function testAnExplicitSoftwareEncoderWhoseClipDoesNotEncodeStopsStartup(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(
            logger: $this->logger,
            preferredEncoder: 'libsvtav1',
            execResults: [new ExecResult("Encoder refused the clip\nConversion failed!\n", 234)],
        );

        $this->expectException(SoftwareEncoderUnavailable::class);
        $this->expectExceptionMessage('The software encoder libsvtav1 did not qualify: Encoder refused the clip | Conversion failed!');
        $prober->probeForWorker();
    }

    public function testAnEncoderSettingThatNamesNoKnownEncoderQualifiesLibx265(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(logger: $this->logger, preferredEncoder: 'libvpx-vp9', execResults: [new ExecResult('', 0)]);

        self::assertSame('libx265', $prober->probeForWorker()->encoder);
    }

    public function testExplicitHardwareEncoderReturnsHardwareProfile(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(
            logger: $this->logger,
            preferredEncoder: 'hevc_nvenc',
            execResults: [
                // validateEncoder: hwaccel + nullsrc test encode
                new ExecResult('', 0),
                // the first trial frame is refused, lying and upright
                new ExecResult('', 1),
                new ExecResult('', 1),
            ],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::Nvenc, $profile->accelerator);
        $this->assertSame('hevc_nvenc', $profile->encoder);
        $this->assertTrue($profile->isHardware());
        $this->assertSame(EncoderProfile::COMMON_FRAME, $profile->maxFrame);
        $this->assertNull($profile->maxUprightFrame);
    }

    public function testExplicitHardwareEncoderFallsBackOnValidationFailure(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(
            logger: $this->logger,
            preferredEncoder: 'hevc_nvenc',
            execResults: [
                // the hardware clip encode fails
                new ExecResult('Error: encoder not found', 1),
                // libx265's clip encodes
                new ExecResult('', 0),
            ],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::None, $profile->accelerator);
        $this->assertSame('libx265', $profile->encoder);
        $this->assertFalse($profile->isHardware());
    }

    public function testExplicitEncoderWithDevicePath(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(
            logger: $this->logger,
            preferredEncoder: 'hevc_vaapi',
            hwAccelDevice: '/dev/dri/renderD128',
            execResults: [
                // validateEncoder for VAAPI (needs init_hw_device + hwupload)
                new ExecResult('', 0),
                new ExecResult('', 1),
                new ExecResult('', 1),
            ],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::Vaapi, $profile->accelerator);
        $this->assertSame('hevc_vaapi', $profile->encoder);
        $this->assertSame('/dev/dri/renderD128', $profile->hwaccelDevice);
    }

    public function testWorkerProbePassesDeviceAsOneArgumentAndBoundsCpuThreads(): void
    {
        $directory = sys_get_temp_dir() . '/baander-probe-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $executable = $directory . '/ffmpeg with spaces';
        $arguments = $directory . '/argv.json';
        // The clip's decode answers with an intact frame comparison; every other command records its argv.
        file_put_contents($executable, '#!' . PHP_BINARY . "\n<?php\nif (preg_grep('/psnr=/', \$argv)) {\n    echo " . var_export(ScriptedNativeExecution::decodedClip(), true) . ";\n    exit(0);\n}\n"
            . "file_put_contents(__DIR__ . '/argv.json', json_encode(['argv' => \$argv, 'threads' => getenv('OMP_NUM_THREADS')]));\n");
        chmod($executable, 0700);
        try {
            $prober = new HardwareCapabilitiesProber(new MediaExecutionPolicy(new DeploymentProfile()), $this->logger, $executable, 'hevc_vaapi', '/dev/dri/device with spaces',
                qualificationDirectory: $directory . '/qualification');
            $profile = $prober->probeForWorker();
            self::assertTrue($profile->isHardware());
            $captured = json_decode((string) file_get_contents($arguments), true, flags: JSON_THROW_ON_ERROR);
            self::assertContains('vaapi=vaapi_0:/dev/dri/device with spaces', $captured['argv']);
            self::assertSame('1', $captured['threads']);
            foreach (['-threads', '-filter_threads', '-filter_complex_threads'] as $flag) {
                self::assertSame('1', $captured['argv'][array_search($flag, $captured['argv'], true) + 1]);
            }
            self::assertSame([], glob($directory . '/qualification/*'));
        } finally {
            self::removeDirectory($directory);
        }
    }

    //
    // Auto-detect: probeHwaccels + probeEncoders (using callback for flexibility)
    //

    public function testAutoDetectNvencWhenAvailable(): void
    {
        $prober = $this->createAutoDetectProber(
            hwaccels: "Hardware acceleration methods:\ncuda\nvaapi\n",
            encoders: " V..... hevc_nvenc              NVIDIA NVENC hevc encoder\n V..... hevc_vaapi              VAAPI hevc encoder\n",
            validationResults: ['hevc_nvenc' => true],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::Nvenc, $profile->accelerator);
        $this->assertSame('hevc_nvenc', $profile->encoder);
    }

    public function testAutoDetectFallsThroughPriorityOrder(): void
    {
        // Only VAAPI hwaccel available, Nvenc absent
        $prober = $this->createAutoDetectProber(
            hwaccels: "Hardware acceleration methods:\nvaapi\n",
            encoders: " V..... hevc_vaapi              VAAPI hevc encoder\n",
            validationResults: ['hevc_vaapi' => true],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::Vaapi, $profile->accelerator);
        $this->assertSame('hevc_vaapi', $profile->encoder);
    }

    public function testAutoDetectFallsBackToSoftwareWhenNothingAvailable(): void
    {
        $prober = $this->createAutoDetectProber(
            hwaccels: "Hardware acceleration methods:\n",
            encoders: "",
            validationResults: [],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::None, $profile->accelerator);
        $this->assertSame('libx265', $profile->encoder);
    }

    public function testAutoDetectStopsStartupWhenTheSoftwareFallbackFailsItsRoundTrip(): void
    {
        $prober = $this->createAutoDetectProber(
            hwaccels: "Hardware acceleration methods:\nvaapi\n",
            encoders: " V..... hevc_vaapi              VAAPI hevc encoder\n",
            validationResults: ['hevc_vaapi' => false, 'libx265' => false],
        );

        $this->expectException(SoftwareEncoderUnavailable::class);
        $this->expectExceptionMessage('The software encoder libx265 did not qualify');
        $prober->probeForWorker();
    }

    public function testAutoDetectSkipsEncoderWhenValidationFails(): void
    {
        $prober = $this->createAutoDetectProber(
            hwaccels: "Hardware acceleration methods:\ncuda\nvaapi\n",
            encoders: " V..... hevc_nvenc              NVIDIA NVENC hevc encoder\n V..... hevc_vaapi              VAAPI hevc encoder\n",
            validationResults: ['hevc_nvenc' => false, 'hevc_vaapi' => true],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::Vaapi, $profile->accelerator);
        $this->assertSame('hevc_vaapi', $profile->encoder);
    }

    public function testAutoDetectTriesTheAcceleratorsH264EncoderWhenItsHevcClipDoesNotDecodeToItsFrames(): void
    {
        $prober = $this->createAutoDetectProber(
            hwaccels: "Hardware acceleration methods:\nvaapi\n",
            encoders: " V..... h264_vaapi              H.264/AVC (VAAPI)\n V..... hevc_vaapi              H.265/HEVC (VAAPI)\n",
            validationResults: ['hevc_vaapi' => true, 'h264_vaapi' => true],
        );
        $prober->decodes = ['hevc_vaapi' => new ExecResult(ScriptedNativeExecution::decodedClip(psnr: 5.3), 0)];

        self::assertSame('h264_vaapi', $prober->probeForWorker()->encoder);
    }

    public function testAutoDetectVideoToolboxSkippedDueToEmptyHwaccelMethod(): void
    {
        $prober = $this->createAutoDetectProber(
            hwaccels: "Hardware acceleration methods:\nvideotoolbox\n",
            encoders: " V..... hevc_videotoolbox       VideoToolbox HEVC encoder\n",
            validationResults: [],
        );
        $prober->probeForWorker();

        // VideoToolbox.ffmpegHwaccelMethod() returns '' → won't match in hwaccels list
        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::None, $profile->accelerator);
    }

    public function testAutoDetectQsv(): void
    {
        $prober = $this->createAutoDetectProber(
            hwaccels: "Hardware acceleration methods:\nqsv\n",
            encoders: " V..... hevc_qsv                Intel QSV HEVC encoder\n",
            validationResults: ['hevc_qsv' => true],
        );
        $prober->probeForWorker();

        $profile = $prober->getProfile();
        $this->assertSame(HardwareAccelerator::Qsv, $profile->accelerator);
        $this->assertSame('hevc_qsv', $profile->encoder);
    }

    //
    // Boot behavior
    //

    public function testWorkerProbeIsIdempotent(): void
    {
        $execCallCount = 0;
        $prober = TestableHardwareCapabilitiesProber::createWithCallback(
            logger: $this->logger,
            preferredEncoder: 'auto',
            callback: function (string $cmd) use (&$execCallCount): ExecResult {
                ++$execCallCount;
                if (str_contains($cmd, '-hwaccels')) {
                    return new ExecResult("cuda\n", 0);
                }
                if (str_contains($cmd, '-encoders')) {
                    return new ExecResult(" V..... hevc_nvenc              NVIDIA NVENC\n", 0);
                }
                return new ExecResult('', 0);
            },
        );

        $prober->probeForWorker();
        $firstProfile = $prober->getProfile();

        $prober->probeForWorker(); // Should not re-probe
        $secondProfile = $prober->getProfile();

        $this->assertSame(11, $execCallCount); // hwaccels + encoders + the clip encode + five trial frames + three upright ones; the double decodes the clip
        $this->assertTrue($firstProfile->equals($secondProfile));
    }

    public function testGetProfileRequiresAnExplicitWorkerProbe(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(logger: $this->logger);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Worker hardware capabilities have not been probed');
        $prober->getProfile();
    }

    //
    // Bitrate multiplier
    //

    public function testBitrateMultiplierFromConstructor(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(
            logger: $this->logger,
            preferredEncoder: 'libx265',
            bitrateMultiplier: 1.5,
            execResults: [new ExecResult('', 0)],
        );
        $prober->probeForWorker();

        $this->assertSame(1.5, $prober->getBitrateMultiplier());
    }

    public function testDefaultBitrateMultiplierIsOne(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(
            logger: $this->logger,
            preferredEncoder: 'libx265',
            execResults: [new ExecResult('', 0)],
        );
        $prober->probeForWorker();

        $this->assertSame(1.0, $prober->getBitrateMultiplier());
    }

    #[DataProvider('invalidBitrateMultipliers')]
    public function testABitrateMultiplierThatIsNotAFiniteNumberAboveZeroStopsTheWorkerAtStartWithAReasonThatNamesIt(float $multiplier, string $shown): void
    {
        try {
            TestableHardwareCapabilitiesProber::create(logger: $this->logger, bitrateMultiplier: $multiplier);
            self::fail('Startup accepted the bitrate multiplier ' . $shown . '.');
        } catch (InvalidBitrateMultiplier $error) {
            self::assertSame('HW_BITRATE_MULTIPLIER must be a finite number above 0, not ' . $shown . '.', $error->getMessage());
            self::assertSame(['reason' => 'invalid_bitrate_multiplier', 'detail' => $error->getMessage()], MediaWorkerFailure::reason($error));
        }
    }

    /** @return iterable<string, array{float, string}> */
    public static function invalidBitrateMultipliers(): iterable
    {
        yield 'zero' => [0.0, '0'];
        yield 'negative' => [-1.0, '-1'];
        yield 'not a number' => [NAN, 'NAN'];
        yield 'infinite' => [INF, 'INF'];
    }

    //
    // Encoder validation command structure
    //

    public function testValidationCommandIncludesInitHwDeviceForVaapi(): void
    {
        $capturedCmd = '';
        $prober = TestableHardwareCapabilitiesProber::createWithCallback(
            logger: $this->logger,
            preferredEncoder: 'hevc_vaapi',
            hwAccelDevice: '/dev/dri/renderD128',
            callback: function (string $cmd) use (&$capturedCmd): ExecResult {
                $capturedCmd = $cmd;
                return new ExecResult('', 0);
            },
        );
        $prober->probeForWorker();

        $this->assertStringContainsString('-init_hw_device vaapi=vaapi_0', $capturedCmd);
        $this->assertStringContainsString('hwupload', $capturedCmd);
        $this->assertStringContainsString('hevc_vaapi', $capturedCmd);
    }

    public function testValidationCommandNoInitDeviceForNvenc(): void
    {
        $capturedCmd = '';
        $prober = TestableHardwareCapabilitiesProber::createWithCallback(
            logger: $this->logger,
            preferredEncoder: 'hevc_nvenc',
            callback: function (string $cmd) use (&$capturedCmd): ExecResult {
                $capturedCmd = $cmd;
                return new ExecResult('', 0);
            },
        );
        $prober->probeForWorker();

        $this->assertStringNotContainsString('-init_hw_device', $capturedCmd);
        $this->assertStringContainsString('hevc_nvenc', $capturedCmd);
    }

    public function testAHardwareEncoderMeasuresItsLargestFrameAscendingUntilTheFirstRefusal(): void
    {
        $trials = [];
        $prober = TestableHardwareCapabilitiesProber::createWithCallback(
            logger: $this->logger,
            preferredEncoder: 'hevc_vaapi',
            hwAccelDevice: '/dev/dri/renderD128',
            callback: static function (string $cmd) use (&$trials): ExecResult {
                if (!str_contains($cmd, '-frames:v 1')) {
                    return new ExecResult('', 0);
                }
                preg_match('/nullsrc=s=(\d+x\d+)/', $cmd, $frame);
                $trials[] = $frame[1];

                return new ExecResult('', in_array($frame[1], ['10240x5760', '3456x6144'], true) ? 1 : 0);
            },
        );

        $profile = $prober->probeForWorker();

        self::assertSame(['6144x3456', '7680x4320', '8192x4320', '10240x5760', '3456x6144'], $trials, 'no frame above the first refusal is tried, nor an upright one the measured frame holds');
        self::assertSame([8192, 4320], $profile->maxFrame);
        self::assertNull($profile->maxUprightFrame);
        self::assertTrue($profile->encodesFrame(2160, 3840));
        self::assertSame([10, 10, 10, 10, 10], $prober->timeouts(trialsOnly: true));
    }

    public function testADeviceThatTakesASquareFrameEncodesAnUpright4KPicture(): void
    {
        $prober = TestableHardwareCapabilitiesProber::createWithCallback(
            logger: $this->logger,
            preferredEncoder: 'h264_vaapi',
            hwAccelDevice: '/dev/dri/renderD128',
            callback: static function (string $cmd): ExecResult {
                if (!str_contains($cmd, '-frames:v 1')) {
                    return new ExecResult('', 0);
                }
                preg_match('/nullsrc=s=(\d+)x(\d+)/', $cmd, $frame);

                return new ExecResult('', max((int) $frame[1], (int) $frame[2]) > 4096 ? 1 : 0);
            },
        );

        $profile = $prober->probeForWorker();

        self::assertSame([EncoderProfile::COMMON_FRAME, [2160, 3840]], [$profile->maxFrame, $profile->maxUprightFrame]);
        self::assertTrue($profile->encodesFrame(2160, 3840));
        self::assertTrue($profile->encodesFrame(3840, 2160));
        self::assertFalse($profile->encodesFrame(3840, 3840), 'neither frame holds it');
    }

    public function testATrialThatTimesOutCountsAsARefusal(): void
    {
        $prober = TestableHardwareCapabilitiesProber::createWithCallback(
            logger: $this->logger,
            preferredEncoder: 'hevc_nvenc',
            callback: static fn (string $cmd): ExecResult => new ExecResult('', str_contains($cmd, 's=7680x4320') ? -1 : 0),
        );

        self::assertSame([6144, 3456], $prober->probeForWorker()->maxFrame);
    }

    public function testAProbeCommandStillRunningAtItsTimeoutIsKilledAndFails(): void
    {
        $prober = new class(new MediaExecutionPolicy(new DeploymentProfile()), $this->createStub(LoggerInterface::class)) extends HardwareCapabilitiesProber {
            /**
             * @param list<string> $command
             * @return array{int, string}
             */
            public function run(array $command, int $timeoutSeconds): array
            {
                $output = $this->exec($command, $timeoutSeconds);

                return [$this->lastExitCode, $output];
            }
        };
        $started = hrtime(true);

        self::assertSame([-1, "The command did not finish within 1 seconds.\n"], $prober->run(['sleep', '5'], 1), 'a timeout names itself as the failure reason');
        self::assertLessThan(4.0, (hrtime(true) - $started) / 1e9);
        self::assertSame([0, ''], $prober->run(['true'], 1));
    }

    public function testSoftwareEncodersKeepTheirKnownLimitsWithoutTrials(): void
    {
        $prober = TestableHardwareCapabilitiesProber::create(logger: $this->logger, preferredEncoder: 'libx264', execResults: [new ExecResult('', 0)]);

        self::assertNull($prober->probeForWorker()->maxFrame);
        self::assertSame([], $prober->timeouts(trialsOnly: true));
    }

    private function configuredProber(string $accelerator, ?string $device, string $preferredEncoder = '', string $qualificationDirectory = ''): HardwareCapabilitiesProber
    {
        $profile = new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12, hardware: new HardwareEncoder($accelerator, $device));

        return new HardwareCapabilitiesProber(new MediaExecutionPolicy($profile), $this->logger,
            preferredEncoder: $preferredEncoder, deploymentProfile: $profile, qualificationDirectory: $qualificationDirectory);
    }

    /** @param list<string> $argv */
    private static function option(array $argv, string $name): ?string
    {
        $index = array_search($name, $argv, true);

        return $index === false ? null : $argv[$index + 1];
    }

    private static function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/baander-probe-' . bin2hex(random_bytes(8));
        mkdir($directory);

        return $directory;
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $entry) {
            is_dir($entry) ? self::removeDirectory($entry) : unlink($entry);
        }
        rmdir($directory);
    }

    /**
     * Helper: create a prober in auto-detect mode with simulated FFmpeg output.
     *
     * @param array<string, bool> $validationResults encoder name → whether its clip encodes; the
     *        libx265 fallback's clip encodes unless the results say otherwise
     */
    private function createAutoDetectProber(
        string $hwaccels,
        string $encoders,
        array $validationResults,
    ): TestableHardwareCapabilitiesProber {
        $validationResults += ['libx265' => true];

        return TestableHardwareCapabilitiesProber::createWithCallback(
            logger: $this->logger,
            preferredEncoder: 'auto',
            callback: function (string $cmd) use ($hwaccels, $encoders, $validationResults): ExecResult {
                if (str_contains($cmd, '-hwaccels')) {
                    return new ExecResult($hwaccels, 0);
                }
                if (str_contains($cmd, '-encoders')) {
                    return new ExecResult($encoders, 0);
                }
                // Validation: extract encoder name from command
                foreach ($validationResults as $encoder => $passes) {
                    if (str_contains($cmd, $encoder)) {
                        return new ExecResult('', $passes ? 0 : 1);
                    }
                }

                return new ExecResult('', 1);
            },
        );
    }
}

/**
 * Simple DTO for exec() return values in tests.
 */
final readonly class ExecResult
{
    public function __construct(
        public string $output,
        public int $exitCode,
    ) {
    }
}

/**
 * Testable subclass that intercepts exec() calls with a queue of pre-configured results.
 */
class TestableHardwareCapabilitiesProber extends HardwareCapabilitiesProber
{
    /** @var list<ExecResult> */
    private array $execQueue = [];

    /** @var \Closure(string): ExecResult|null */
    private ?\Closure $callback = null;

    /** @var list<array{string, int}> each command run and its timeout */
    private array $runs = [];

    /** @var array<string, ExecResult> the decode of a clip by its encoder; an intact decode for any other */
    public array $decodes = [];

    /** The encoder of the last command that named one. */
    private string $encoder = '';

    /** @return list<int> */
    public function timeouts(bool $trialsOnly = false): array
    {
        $runs = array_filter($this->runs, static fn (array $run): bool => !$trialsOnly || str_contains($run[0], '-frames:v 1'));

        return array_values(array_map(static fn (array $run): int => $run[1], $runs));
    }

    /**
     * @param list<ExecResult> $execResults
     */
    public static function create(
        LoggerInterface $logger,
        string $preferredEncoder = '',
        string $hwAccelDevice = '',
        float $bitrateMultiplier = 1.0,
        array $execResults = [],
    ): self {
        $instance = new self(new MediaExecutionPolicy(new DeploymentProfile()), $logger, '/usr/bin/ffmpeg', $preferredEncoder, $hwAccelDevice, $bitrateMultiplier);
        $instance->execQueue = $execResults;

        return $instance;
    }

    /**
     * @param \Closure(string): ExecResult|null $callback
     */
    public static function createWithCallback(
        LoggerInterface $logger,
        string $preferredEncoder = '',
        string $hwAccelDevice = '',
        float $bitrateMultiplier = 1.0,
        ?\Closure $callback = null,
    ): self {
        $instance = new self(new MediaExecutionPolicy(new DeploymentProfile()), $logger, '/usr/bin/ffmpeg', $preferredEncoder, $hwAccelDevice, $bitrateMultiplier);
        $instance->callback = $callback;

        return $instance;
    }

    protected function exec(array $command, int $timeoutSeconds = 30): string
    {
        $cmd = implode(' ', $command);
        if (str_contains($cmd, 'psnr=')) {
            $result = $this->decodes[$this->encoder] ?? new ExecResult(ScriptedNativeExecution::decodedClip(), 0);
            $this->lastExitCode = $result->exitCode;

            return $result->output;
        }
        $codec = array_search('-c:v', $command, true);
        if ($codec !== false) {
            $this->encoder = $command[$codec + 1];
        }
        $this->runs[] = [$cmd, $timeoutSeconds];
        if ($this->callback !== null) {
            $result = ($this->callback)($cmd);
            $this->lastExitCode = $result->exitCode;

            return $result->output;
        }

        if ($this->execQueue === []) {
            throw new \LogicException(sprintf('Unexpected exec() call (no more queued results): %s', $cmd));
        }

        $result = array_shift($this->execQueue);
        $this->lastExitCode = $result->exitCode;

        return $result->output;
    }
}

/**
 * A native execution peer that answers as FFmpeg would: every encode with one exit code and error
 * output, and the decode of a clip with the frame comparison scripted for the clip's encoder.
 */
final class ScriptedNativeExecution implements NativeExecutionClientInterface
{
    /** @var list<array{list<string>, float}> each command submitted and its timeout */
    public array $submitted = [];

    /** @var array<string, array{exitCode: int, stdout: string, stderr: string}> */
    private array $results = [];

    private string $clipEncoder = '';

    /** @param array<string, string> $decodes the decode output of a clip by its encoder; an intact decode for any other */
    public function __construct(
        private readonly array $decodes = [],
        private readonly int $encodeExitCode = 0,
        private readonly string $encodeError = '',
    ) {
    }

    /**
     * The output of a clip's decode: one PSNR line per frame pair, the last at $lowFrame when given,
     * then the errors the decoder logged.
     */
    public static function decodedClip(float $psnr = 45.0, int $frames = 30, int $errors = 0, ?float $lowFrame = null): string
    {
        $lines = [];
        for ($n = 1; $n <= $frames; ++$n) {
            $value = $n === $frames && $lowFrame !== null ? $lowFrame : $psnr;
            $formatted = is_infinite($value) ? 'inf' : sprintf('%.2f', $value);
            $lines[] = sprintf('n:%d mse_avg:1.00 mse_y:1.00 mse_u:1.00 mse_v:1.00 psnr_avg:%s psnr_y:%s psnr_u:%s psnr_v:%s ', $n, $formatted, $formatted, $formatted, $formatted);
        }
        for ($error = 0; $error < $errors; ++$error) {
            $lines[] = '[hevc @ 0x1] [error] The cu_qp_delta -42 is outside the valid range [-26, 25].';
        }

        return implode("\n", $lines) . "\n";
    }

    /** @return list<string> the encoder of each clip encoded, in order */
    public function encoders(): array
    {
        $clips = array_filter($this->submitted, static fn (array $submission): bool => in_array('dash', $submission[0], true));

        return array_values(array_map(static fn (array $submission): string => $submission[0][array_search('-c:v', $submission[0], true) + 1], $clips));
    }

    public function handshake(): array
    {
        return ['ready' => true];
    }

    public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
    {
        $this->submitted[] = [$argv, $executionTimeoutSeconds];
        $handle = new NativeExecutionHandle(sprintf('%064x', count($this->submitted)), 1);
        if (preg_grep('/psnr=/', $argv) !== []) {
            $output = explode("\n", $this->decodes[$this->clipEncoder] ?? self::decodedClip());
            $frames = preg_grep('/^n:/', $output) ?: [];
            // FFmpeg ends each PSNR line with a newline.
            $this->results[$handle->token] = ['exitCode' => 0, 'stdout' => implode('', array_map(static fn (string $line): string => $line . "\n", $frames)),
                'stderr' => implode("\n", array_diff_key($output, $frames))];

            return $handle;
        }
        if (in_array('dash', $argv, true)) {
            $this->clipEncoder = $argv[array_search('-c:v', $argv, true) + 1];
            $directory = dirname($argv[array_key_last($argv)]);
            foreach (['manifest.mpd', 'init-0.mp4', 'track-0-seg-00001.m4s'] as $file) {
                file_put_contents($directory . '/' . $file, '');
            }
        }
        $this->results[$handle->token] = ['exitCode' => $this->encodeExitCode, 'stdout' => '', 'stderr' => $this->encodeError];

        return $handle;
    }

    public function inspect(NativeExecutionHandle $handle): array
    {
        return ['state' => 'exited'] + $this->results[$handle->token];
    }

    public function signal(NativeExecutionHandle $handle, string $signal): array
    {
        return [];
    }

    public function release(NativeExecutionHandle $handle): bool
    {
        return true;
    }
}
