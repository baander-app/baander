<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Encodes with h264_vaapi on the host's render node. The test skips where the node is absent or this
 * user cannot open it, and where the node's driver encodes no H.264.
 */
trait StreamsOnTheRenderNode
{
    private const string RENDER_NODE = '/dev/dri/renderD128';

    private const string ENCODER = 'h264_vaapi';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-vaapi-stream-' . bin2hex(random_bytes(6));
        if (!is_readable(self::RENDER_NODE) || !is_writable(self::RENDER_NODE)) {
            self::markTestSkipped(self::RENDER_NODE . ' is absent or this user cannot open it.');
        }
        $encode = new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
            '-init_hw_device', 'vaapi=va:' . self::RENDER_NODE, '-filter_hw_device', 'va',
            '-f', 'lavfi', '-i', 'testsrc2=s=256x144:r=24:d=1', '-vf', 'format=nv12,hwupload',
            '-c:v', self::ENCODER, '-f', 'null', '-']);
        $encode->setTimeout(60);
        $encode->run();
        if (!$encode->isSuccessful()) {
            $error = trim($encode->getErrorOutput());
            self::markTestSkipped(sprintf('%s does not encode %s: %s', self::RENDER_NODE, self::ENCODER, $error));
        }
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private static function encoder(VideoProbeResult $probe): SegmentEncoder
    {
        return new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), self::profile($probe));
    }

    private static function profile(VideoProbeResult $probe): EncoderProfile
    {
        return EncoderProfile::fromEncoderName(self::ENCODER, self::RENDER_NODE)->withDecoderForSource($probe->videoCodec);
    }
}
