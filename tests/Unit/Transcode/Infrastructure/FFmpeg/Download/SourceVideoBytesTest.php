<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\SourceVideoBytes;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SourceVideoBytesTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/baander-source-bytes-' . bin2hex(random_bytes(6));
        mkdir($this->work);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->work);
    }

    public function testTheListingGroupsThePacketsFromEachKeyframeInPresentationOrder(): void
    {
        $index = SourceVideoBytes::fromListing([
            'stream|time_base=1/1000',
            'format|start_time=0.500000',
            // A leading B-frame before the first keyframe, then two groups in decode order.
            'packet|pts=480|dts=440|size=70|flags=__',
            'packet|pts=500|dts=460|size=1000|flags=K__',
            'packet|pts=580|dts=480|size=300|flags=__',
            'packet|pts=540|dts=500|size=100|flags=__',
            'packet|pts=N/A|dts=520|size=90|flags=__',
            'packet|pts=620|dts=600|size=800|flags=K_',
            'packet|pts=660|dts=620|size=200|flags=__|',
            'packet|pts=700|dts=640|size=50|flags=_D',
        ]);

        self::assertSame([
            ['start' => 0, 'frames' => 4, 'bytes' => 1490],
            ['start' => 120_000, 'frames' => 2, 'bytes' => 1000],
        ], $index->groups);
        self::assertSame(2560, $index->bytes, 'Every packet counts, those before the first keyframe too; discarded ones do not.');
        self::assertSame(160_000, $index->end);
        self::assertSame(160_000, $index->length());
    }

    public function testTheIndexIsCachedByTheSourcesContentHash(): void
    {
        $source = $this->work . '/source.mkv';
        $encoded = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=s=160x90:r=25:d=4', '-c:v', 'libx264', '-g', '25', $source], 120);
        self::assertSame(0, $encoded['code'], $encoded['error']);
        $measured = new SourceVideoBytes(cacheDirectory: $this->work . '/cache')->index(VideoSourceInput::file($source), null, 'sha256:film', $this->work);

        $cached = new SourceVideoBytes('/nonexistent/ffprobe', $this->work . '/cache')->index(VideoSourceInput::file($source), null, 'sha256:film', $this->work);

        self::assertNotNull($measured);
        self::assertEquals($measured, $cached, 'The cached index answers without reading a packet.');
        self::assertCount(4, $measured->groups);
        $frames = array_sum(array_column($measured->groups, 'frames'));
        $bytes = array_sum(array_column($measured->groups, 'bytes'));
        self::assertSame(100, $frames);
        self::assertSame($bytes, $measured->bytes);
    }
}
