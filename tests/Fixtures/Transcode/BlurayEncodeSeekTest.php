<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Transcode\Application\Port\FFmpegPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Encodes the feature of the synthetic HDMV disc from its second segment with the encoder's own
 * arguments, under the disc runtime's confinement. The title is entered at the disc reader's entry
 * point at 4 s, and the frames the encoder receives are those a decode from the title start passes
 * at 6 s; the presentation then starts on the marker's green and turns blue at 8 s. The feature is
 * described in BlurayCopyPresentationTest, which this check runs beside, by hand in the worker image.
 */
final class BlurayEncodeSeekTest extends TestCase
{
    /** The marker box at the 640×360 of the 360p tier. */
    private const string MARKER_CROP = 'crop=1:1:64:42,format=rgb24';

    /** @return iterable<string, array{string}> */
    public static function backups(): iterable
    {
        yield 'folder' => ['hdmv'];
        yield 'image' => ['hdmv.iso'];
    }

    #[DataProvider('backups')]
    public function testASeekedEncodeEntersAtAnEntryPointAndStartsOnTheFrameAtItsStart(string $backup): void
    {
        $fixtures = getenv('BAANDER_BLURAY_FIXTURES');
        if (!is_string($fixtures) || $fixtures === '' || !is_executable(NativeMediaCommand::CONFINEMENT_LAUNCHER)) {
            self::markTestSkipped('Needs BAANDER_BLURAY_FIXTURES and the disc runtime of the worker image.');
        }
        $fixtures = rtrim($fixtures, '/');
        [$points, $keyframeGap] = BlurayCopyPresentationTest::entryPoints($fixtures, $backup);
        $source = VideoSourceInput::disc($fixtures . '/' . $backup, new DiscTitle(DiscFormat::Bluray, 1), [], $points, $keyframeGap);
        $output = sys_get_temp_dir() . '/baander-bluray-encode-' . (random_bytes(8) |> bin2hex(...));
        mkdir($output, 0700);
        try {
            $raw = json_decode($this->confined(FFprobeArguments::video($source), $source), true, flags: JSON_THROW_ON_ERROR);
            $probe = VideoProbeResult::fromProbeOutput($raw)->withSelectedAudioStream(1);
            $encoder = new SegmentEncoder(
                new MediaExecutionPolicy(new DeploymentProfile()),
                $this->createStub(FFmpegPortInterface::class),
                $this->createStub(TranscodeStoragePortInterface::class),
                EncoderProfile::software('libx264'),
            );
            $tier = QualityTier::p360();
            $arguments = static fn(?int $segment): array => $encoder->buildStreamArgs(
                $source, $tier, $encoder->buildVideoFilters($probe, $tier), $output, $segment,
                audioStreamIndex: $probe->selectedAudioStreamOrdinal() ?? 0, audioProfile: AudioProfile::streamingStereo(),
                audioFilters: $encoder->buildAudioFiltersForProfile($probe, AudioProfile::streamingStereo()),
                sourceFrameRate: $probe->framerate, sourceStartTime: $probe->containerStartTime,
            );
            $seek = $arguments(1);
            $entry = $source->blurayEntryBefore(6.0);
            self::assertNotNull($entry);
            self::assertCount(2, array_keys($seek, '-skip_initial_bytes', true), 'Both inputs read from an entry point');
            self::assertSame((string) $entry['offset'], $seek[array_search('-skip_initial_bytes', $seek, true) + 1]);
            self::assertNotContains('-ss', $seek);

            $entered = $this->frameHashes($seek, null, $source);
            $fromStart = $this->frameHashes($arguments(null), 6.0, $source);
            self::assertCount(6 * 24, $entered);
            self::assertSame($fromStart, $entered, 'The encoder receives the frames from 6 s on');

            $this->confined($seek, $source, [$output]);
            $manifest = $output . '/manifest.mpd';
            self::assertSame([[0, 255, 0], [0, 255, 0], [0, 0, 255]], array_map(fn(float $time): array => $this->marker($manifest, $time), [0.0, 1.9, 2.1]));
            self::assertEqualsWithDelta(6.012, $this->audioSeconds($manifest), 0.05);
        } finally {
            foreach (glob($output . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($output);
        }
    }

    /**
     * With the feature's PGS stream burned in, the overlay runs on the title's clock before the trim, so
     * the encode entered at the entry point draws the frames a decode from the start draws at 6 s. The
     * feature shows its subtitle from 1 to 4 s, so these frames carry none; the check covers the burn-in
     * graph on an entered title.
     */
    #[DataProvider('backups')]
    public function testASeekedEncodeBurnsInTheTitlesOwnSubtitleStream(string $backup): void
    {
        $fixtures = getenv('BAANDER_BLURAY_FIXTURES');
        if (!is_string($fixtures) || $fixtures === '' || !is_executable(NativeMediaCommand::CONFINEMENT_LAUNCHER)) {
            self::markTestSkipped('Needs BAANDER_BLURAY_FIXTURES and the disc runtime of the worker image.');
        }
        $fixtures = rtrim($fixtures, '/');
        [$points, $keyframeGap] = BlurayCopyPresentationTest::entryPoints($fixtures, $backup);
        $source = VideoSourceInput::disc($fixtures . '/' . $backup, new DiscTitle(DiscFormat::Bluray, 1), [], $points, $keyframeGap);
        $output = sys_get_temp_dir() . '/baander-bluray-burn-in-' . (random_bytes(8) |> bin2hex(...));
        mkdir($output, 0700);
        try {
            $raw = json_decode($this->confined(FFprobeArguments::video($source), $source), true, flags: JSON_THROW_ON_ERROR);
            $probe = VideoProbeResult::fromProbeOutput($raw)->withSelectedAudioStream(1);
            $encoder = new SegmentEncoder(
                new MediaExecutionPolicy(new DeploymentProfile()),
                $this->createStub(FFmpegPortInterface::class),
                $this->createStub(TranscodeStoragePortInterface::class),
                EncoderProfile::software('libx264'),
            );
            $tier = QualityTier::p360();
            $arguments = static fn(?int $segment): array => $encoder->buildStreamArgs(
                $source, $tier, $encoder->buildVideoFilters($probe, $tier), $output, $segment,
                audioStreamIndex: $probe->selectedAudioStreamOrdinal() ?? 0, audioProfile: AudioProfile::streamingStereo(),
                audioFilters: $encoder->buildAudioFiltersForProfile($probe, AudioProfile::streamingStereo()),
                sourceFrameRate: $probe->framerate, subtitleBurnIn: new SubtitleBurnIn($source->path, true, 3),
                sourceStartTime: $probe->containerStartTime,
            );
            $seek = $arguments(1);
            $zero = $arguments(null);
            $graph = static fn(array $command): string => $command[array_search('-filter_complex', $command, true) + 1];
            $overlay = 'overlay=eof_action=pass:shortest=0';
            self::assertStringContainsString($overlay . ',trim=start=0,', $graph($seek));

            $trimmed = str_replace($overlay, $overlay . ',trim=start=6.000000', $graph($zero));
            $entered = $this->burnedFrameHashes($seek, $graph($seek), $source);
            $fromStart = $this->burnedFrameHashes($zero, $trimmed, $source);
            self::assertCount(6 * 24, $entered);
            self::assertSame($fromStart, $entered);

            $this->confined($seek, $source, [$output]);
            self::assertSame([[0, 255, 0], [0, 0, 255]], array_map(fn(float $time): array => $this->marker($output . '/manifest.mpd', $time), [0.0, 2.1]));
        } finally {
            foreach (glob($output . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($output);
        }
    }

    /**
     * The MD5 of each frame a burn-in encode's graph passes to the encoder.
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    private function burnedFrameHashes(array $arguments, string $graph, VideoSourceInput $source): array
    {
        $inputs = array_slice($arguments, 1, array_search('-map', $arguments, true) - 1);
        $decode = [$arguments[0], ...$inputs, '-filter_complex', $graph, '-map', '[burned]', '-f', 'framemd5', '-'];
        $hashes = [];
        foreach (explode("\n", $this->confined($decode, $source)) as $line) {
            if (preg_match('/,\s*([0-9a-f]{32})$/D', trim($line), $match) === 1 && !str_starts_with($line, '#')) {
                $hashes[] = $match[1];
            }
        }

        return $hashes;
    }

    /**
     * Runs a command under the disc confinement and returns its standard output.
     *
     * @param list<string> $command
     * @param list<string> $writable
     */
    private function confined(array $command, VideoSourceInput $source, array $writable = []): string
    {
        $process = new Process(DiscInputConfinement::command($command, $source, $writable));
        $process->setTimeout(120);
        $process->mustRun();

        return $process->getOutput();
    }

    /**
     * The MD5 of each video frame an encode's arguments pass to the encoder, its filters applied; a
     * decode from the title start is trimmed at `$from`.
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    private function frameHashes(array $arguments, ?float $from, VideoSourceInput $source): array
    {
        $inputs = array_slice($arguments, 1, array_search('-map', $arguments, true) - 1);
        $filters = $arguments[array_search('-vf', $arguments, true) + 1];
        $decode = [$arguments[0], ...$inputs, '-map', '0:V:0', '-vf', ($from === null ? '' : sprintf('trim=start=%.6f,', $from)) . $filters, '-f', 'framemd5', '-'];
        $hashes = [];
        foreach (explode("\n", $this->confined($decode, $source)) as $line) {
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
