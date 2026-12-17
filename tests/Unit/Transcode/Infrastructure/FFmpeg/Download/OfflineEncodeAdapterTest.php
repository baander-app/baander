<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineEncodeAdapter;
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
        $adapter = new OfflineEncodeAdapter($store);
        self::assertNull($adapter->qualifiedDownloadEncoders());

        $store->publish(EncoderProfile::software(), 1.0, 'worker-baander');
        self::assertNull($adapter->qualifiedDownloadEncoders());

        $download = new QualifiedDownloadEncoders(str_repeat('b', 32), [
            new DownloadEncoder('libsvtav1', 'av1', HardwareAccelerator::None, '', [10 => ['quality' => 'crf']]),
        ]);
        $store->publish(EncoderProfile::software(), 1.0, 'worker-baander', $download);
        self::assertEquals($download, $adapter->qualifiedDownloadEncoders());
    }
}
