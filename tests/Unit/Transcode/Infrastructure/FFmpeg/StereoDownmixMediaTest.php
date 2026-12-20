<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Downmixes eight-channel sources through the stereo profile's filter chain and measures each
 * speaker pair's tone in both stereo channels. The sources are WAVE files whose channel mask names
 * their layout, so the probe and the decoded frames agree whichever decoder runs.
 */
final class StereoDownmixMediaTest extends TestCase
{
    private const int RATE = 48_000;

    /** The tone of each source channel, one per speaker pair: front, centre, LFE, back, then the eighth pair. */
    private const array TONES = [250, 250, 330, 60, 440, 440, 550, 550];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-stereo-downmix-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /**
     * @param array<int, float|null> $levels each tone's expected level in both stereo channels, in dB
     *                                       against the source channel; null leaves it unmeasured
     */
    #[DataProvider('eightChannelLayouts')]
    public function testEveryPairOfAnEightChannelSourceReachesBothStereoChannels(string $layout, array $levels): void
    {
        $source = $this->directory . '/source.wav';
        $tones = implode('|', array_map(static fn (int $tone): string => sprintf('0.1*sin(2*PI*%d*t)', $tone), self::TONES));
        $this->media(['/usr/bin/ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-f', 'lavfi',
            '-i', sprintf('aevalsrc=%s:s=%d:d=1:c=%s', $tones, self::RATE, $layout), '-c:a', 'pcm_f32le', $source]);
        $probe = VideoProbeResult::fromProbeOutput(json_decode(
            $this->media(['/usr/bin/ffprobe', '-v', 'error', '-show_streams', '-of', 'json', $source]), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame($layout, $probe->audioChannelLayout, 'The WAVE file carries its layout.');
        $filters = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::software('libx264'))
            ->buildAudioFiltersForProfile($probe, AudioProfile::streamingStereo());
        $output = $this->directory . '/stereo.f32';
        $this->media(['/usr/bin/ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-threads', '1', '-i', $source,
            '-af', $filters, '-c:a', 'pcm_f32le', '-f', 'f32le', $output]);
        $samples = unpack('g*', (string) file_get_contents($output));
        self::assertIsArray($samples);
        $samples = array_values($samples);

        foreach ($levels as $tone => $expected) {
            if ($expected === null) {
                continue;
            }
            foreach (['left' => 0, 'right' => 1] as $side => $channel) {
                self::assertEqualsWithDelta($expected, self::levelDb($samples, $channel, $tone), 0.5,
                    sprintf('%s: the %d Hz pair in the %s channel, through %s', $layout, $tone, $side, $filters));
            }
        }
    }

    /** @return iterable<string, array{string, array<int, float|null>}> */
    public static function eightChannelLayouts(): iterable
    {
        // FFmpeg's downmix from the frames' labels: the front-centre pair at unity or the top-front pair
        // at -3 dB, the front pair at unity, the centre and back pair at -3 dB, and the LFE left out.
        yield 'front centre pair' => ['7.1(wide)', [550 => 0.0, 250 => 0.0, 330 => -3.0, 60 => null, 440 => -3.0]];
        yield 'top front pair' => ['5.1.2(back)', [550 => -3.0, 250 => 0.0, 330 => -3.0, 60 => null, 440 => -3.0]];
        // The ITU pan: side and back at 0.1847, front and centre at 0.2612, LFE at 0.0739.
        yield '7.1 through the ITU pan' => ['7.1', [550 => -14.67, 250 => -11.66, 330 => -11.66, 60 => -22.63, 440 => -14.67]];
    }

    /**
     * The tone's amplitude in one channel of interleaved stereo, by a Goertzel filter over half a
     * second from a quarter second in, in dB against the source's 0.1.
     *
     * @param list<float> $samples
     */
    private static function levelDb(array $samples, int $channel, int $tone): float
    {
        $count = self::RATE / 2;
        $first = self::RATE / 4;
        self::assertGreaterThanOrEqual(2 * ($first + $count), count($samples));
        $coefficient = 2 * cos(2 * M_PI * $tone / self::RATE);
        $previous = 0.0;
        $before = 0.0;
        for ($index = 0; $index < $count; ++$index) {
            $current = $samples[2 * ($first + $index) + $channel] + $coefficient * $previous - $before;
            $before = $previous;
            $previous = $current;
        }
        $amplitude = 2 * sqrt(max(0.0, $previous ** 2 + $before ** 2 - $coefficient * $previous * $before)) / $count;

        return 20 * log10(max($amplitude, 1e-9) / 0.1);
    }

    /** @param list<string> $arguments */
    private function media(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(60);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return $process->getOutput();
    }
}
