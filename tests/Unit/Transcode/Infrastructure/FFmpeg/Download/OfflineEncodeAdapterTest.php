<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\CopiedAudioRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadSubtitles;
use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineDownloadEncode;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineEncodeAdapter;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\Download\QualityLevels;
use App\Transcode\Infrastructure\FFmpeg\Download\SampleEncoder;
use App\Transcode\Infrastructure\FFmpeg\Download\SourceVideoBytes;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class OfflineEncodeAdapterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-offline-encode-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testTheQualifiedDownloadEncodersAreThoseTheWorkerLastPublished(): void
    {
        $store = new WorkerEncoderCapabilitiesSnapshotStore($this->directory . '/capabilities.json');
        $adapter = new OfflineEncodeAdapter($store, new OfflineDownloadEncode(
            $this->createStub(VideoPortInterface::class),
            $this->createStub(SystemSettingsPortInterface::class),
            new AacImplementationProbe('/usr/bin/ffmpeg'),
            new ChunkPlanner(),
            new DownloadCommandBuilder(),
            new OfflineMuxer(),
            new HdrSideDataProbe(),
            new SampleEncoder(new SourceVideoBytes(), new DownloadCommandBuilder(), new OfflineMuxer(), new VmafScorer()),
            new DownloadSubtitles($this->createStub(VideoSubtitleInventoryPort::class), $this->createStub(LibraryMediaFilesInterface::class)),
            new CopiedAudioRate(),
        ));
        self::assertNull($adapter->qualifiedDownloadEncoders());

        $store->publish(EncoderProfile::software(), 1.0, 'worker-baander');
        self::assertNull($adapter->qualifiedDownloadEncoders());

        $download = new QualifiedDownloadEncoders(str_repeat('b', 32), [
            new DownloadEncoder('libsvtav1', 'av1', HardwareAccelerator::None, '', [10 => ['quality' => 'crf']]),
        ]);
        $store->publish(EncoderProfile::software(), 1.0, 'worker-baander', $download);
        self::assertEquals($download, $adapter->qualifiedDownloadEncoders());
        self::assertSame('libsvtav1 ' . str_repeat('b', 32) . ' software crf=' . QualityLevels::value('libsvtav1', 3), $adapter->sampleIdentity('av1', true, 3), 'Samples are told apart by encoder, build, tone-mapping path and quality value.');
        self::assertNotSame($adapter->sampleIdentity('av1', true, 3), $adapter->sampleIdentity('av1', true, 4));
        self::assertNull($adapter->sampleIdentity('av1', false, 3), 'No qualified encoder makes 8-bit AV1 here.');

        $vvc = new QualifiedDownloadEncoders($download->ffmpegBuild, [
            new DownloadEncoder('libvvenc', 'vvc', HardwareAccelerator::None, '', [10 => ['quality' => 'qp']]),
        ]);
        $store->publish(EncoderProfile::software(), 1.0, 'worker-baander', $vvc);
        self::assertSame('libvvenc ' . str_repeat('b', 32) . ' software qp=' . QualityLevels::value('libvvenc', 3), $adapter->sampleIdentity('vvc', false, 3), 'VVC is encoded at 10 bits even from an SDR source.');
        self::assertSame('libvvenc ' . str_repeat('b', 32) . ' software qp=' . QualityLevels::value('libvvenc', 3), $adapter->sampleIdentity('vvc', true, 3), 'VVC keeps 10 bits for HDR too.');

        $lavapipe = new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 19.1.7, 256 bits)', '', ['libsvtav1' => [10]]);
        $store->publish(EncoderProfile::software(), 1.0, 'worker-baander', new QualifiedDownloadEncoders($download->ffmpegBuild, $download->encoders, [$lavapipe]));
        self::assertSame('libsvtav1 ' . str_repeat('b', 32) . ' libplacebo-lavapipe crf=' . QualityLevels::value('libsvtav1', 3), $adapter->sampleIdentity('av1', true, 3), 'A worker that gains a libplacebo device measures its samples again.');
    }
}
