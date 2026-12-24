<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use PHPUnit\Framework\TestCase;

final class WorkerEncoderCapabilitiesSnapshotStoreTest extends TestCase
{
    private string $directory;
    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-capabilities-' . bin2hex(random_bytes(8));
        $this->path = $this->directory . '/capabilities.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testMissingSnapshotIsUnavailableWithoutCreatingStorage(): void
    {
        self::assertNull(new WorkerEncoderCapabilitiesSnapshotStore($this->path)->read());
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testPublishedWorkerEvidenceRoundTripsItsProfileAndProvenance(): void
    {
        $profile = EncoderProfile::fromEncoderName('hevc_vaapi', '/dev/dri/renderD128');
        $store = new WorkerEncoderCapabilitiesSnapshotStore($this->path);
        $store->publish($profile, 1.25, 'worker-baander');
        $snapshot = $store->read();
        self::assertNotNull($snapshot);
        self::assertSame($profile->jsonSerialize(), $snapshot->profile->jsonSerialize());
        self::assertSame(1.25, $snapshot->bitrateMultiplier);
        self::assertSame('worker-baander', $snapshot->workerIdentity);
        self::assertGreaterThanOrEqual(time() - 5, $snapshot->observedAt);
    }

    public function testAMeasuredFrameRoundTripsAndAMalformedOneIsUnavailable(): void
    {
        $store = new WorkerEncoderCapabilitiesSnapshotStore($this->path);
        $store->publish(EncoderProfile::fromEncoderName('hevc_vaapi', '/dev/dri/renderD128')->withMaxFrame(7680, 4320)->withMaxUprightFrame(3456, 6144), 1.0, 'worker-baander');
        $profile = $store->read()?->profile;
        self::assertSame([[7680, 4320], [3456, 6144]], [$profile?->maxFrame, $profile?->maxUprightFrame]);

        $published = json_decode((string) file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR);
        foreach (['maxFrame', 'maxUprightFrame'] as $frame) {
            $malformed = $published;
            $malformed['profile'][$frame] = [7680, 0];
            file_put_contents($this->path, json_encode($malformed, JSON_THROW_ON_ERROR));
            self::assertNull($store->read(), $frame);
        }
    }

    public function testHistoricalObservationRemainsEvidenceWithoutClaimingLiveness(): void
    {
        $store = new WorkerEncoderCapabilitiesSnapshotStore($this->path);
        $store->publish(EncoderProfile::software(), 1.0, 'worker-baander');
        $published = json_decode((string) file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR);
        $published['observedAt'] = time() - 86401;
        file_put_contents($this->path, json_encode($published, JSON_THROW_ON_ERROR));
        self::assertSame($published['observedAt'], $store->read()?->observedAt);
    }

    public function testTheDownloadEncodersRoundTripBesideTheLiveProfile(): void
    {
        $download = new QualifiedDownloadEncoders(str_repeat('a', 32), [
            new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr']]),
            new DownloadEncoder('hevc_vaapi', 'hevc', HardwareAccelerator::Vaapi, '/dev/dri/renderD128', [8 => ['bitrate' => 'vbr', 'size' => 'vbr'], 10 => ['quality' => 'qvbr']], 'radeonsi'),
        ], [
            new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 19.1.7, 256 bits)', '', ['libx264' => [8]]),
            new LibplaceboDevice('radv', 'AMD Radeon Graphics (RADV GFX1201)', '/dev/dri/renderD128', ['libx264' => [8], 'hevc_vaapi' => [8, 10]]),
        ]);
        $store = new WorkerEncoderCapabilitiesSnapshotStore($this->path);
        $store->publish(EncoderProfile::software('libx264'), 1.0, 'worker-baander', $download);

        $snapshot = $store->read();

        self::assertNotNull($snapshot);
        self::assertSame('libx264', $snapshot->profile->encoder);
        self::assertNotNull($snapshot->download);
        self::assertEquals($download, $snapshot->download);
        self::assertTrue($snapshot->download->encoders[1]->covers(10, DownloadRateMode::Quality));
        self::assertFalse($snapshot->download->encoders[1]->covers(10, DownloadRateMode::Bitrate));
        self::assertTrue($snapshot->download->libplacebo[1]->feeds('hevc_vaapi', 10));
        self::assertSame('lavapipe', $snapshot->download->libplaceboDevice()?->driver, 'An unmeasured GPU is recorded and left unused.');
    }

    public function testTheLiveSnapshotReadsTheSameWithoutOrWithAnUnreadableDownloadSection(): void
    {
        $store = new WorkerEncoderCapabilitiesSnapshotStore($this->path);
        $store->publish(EncoderProfile::fromEncoderName('hevc_vaapi', '/dev/dri/renderD128'), 1.25, 'worker-baander');
        $published = json_decode((string) file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['version', 'observedAt', 'workerIdentity', 'profile', 'bitrateMultiplier'], array_keys($published));
        $live = $store->read();
        self::assertNotNull($live);
        self::assertNull($live->download);

        $unreadable = [
            ['ffmpegBuild' => 'not-a-digest', 'encoders' => [], 'libplacebo' => []],
            ['ffmpegBuild' => str_repeat('a', 32), 'encoders' => [['encoder' => 'libx264', 'codec' => 'h264', 'accelerator' => 'none', 'device' => '', 'controls' => [12 => ['quality' => 'crf']]]], 'libplacebo' => []],
            ['ffmpegBuild' => str_repeat('a', 32), 'encoders' => [['encoder' => 'libx264', 'codec' => 'h264', 'accelerator' => 'none', 'device' => '', 'controls' => [8 => ['fastest' => 'crf']]]], 'libplacebo' => []],
            ['ffmpegBuild' => str_repeat('a', 32), 'encoders' => [], 'libplacebo' => [['driver' => 'lavapipe', 'name' => 'llvmpipe', 'vaapiDevice' => '', 'encoders' => ['libx264' => [12]]]]],
            ['ffmpegBuild' => str_repeat('a', 32), 'encoders' => []],
            'download',
        ];
        foreach ($unreadable as $download) {
            file_put_contents($this->path, json_encode([...$published, 'download' => $download], JSON_THROW_ON_ERROR));
            $snapshot = $store->read();
            self::assertNotNull($snapshot);
            self::assertSame($live->profile->jsonSerialize(), $snapshot->profile->jsonSerialize());
            self::assertSame([$live->bitrateMultiplier, $live->workerIdentity, $live->observedAt], [$snapshot->bitrateMultiplier, $snapshot->workerIdentity, $snapshot->observedAt]);
            self::assertNull($snapshot->download);
        }
    }

    public function testMalformedIncompleteAndFutureDatedEvidenceIsUnavailable(): void
    {
        $store = new WorkerEncoderCapabilitiesSnapshotStore($this->path);
        $store->publish(EncoderProfile::software(), 1.0, 'worker-baander');
        $published = json_decode((string) file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR);
        $cases = ['{', '{}', json_encode([...$published, 'version' => 2]), json_encode([...$published, 'observedAt' => time() + 3600]), json_encode([...$published, 'profile' => ['encoder' => 'libx265']]), json_encode([...$published, 'profile' => [...$published['profile'], 'accelerator' => 'invalid']])];
        foreach ($cases as $json) {
            file_put_contents($this->path, $json);
            self::assertNull($store->read());
        }
    }
}
