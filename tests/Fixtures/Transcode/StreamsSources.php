<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SourceFrame;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use Symfony\Component\Process\Process;

/** Runs a SegmentEncoder's streaming command on a source and reads what it published. The test creates and removes $directory. */
trait StreamsSources
{
    private string $directory;

    /** What the library reads of a video file. */
    private function videoProbe(string $source): VideoProbeResult
    {
        $output = $this->runMedia(FFprobeArguments::video(VideoSourceInput::file($source)));

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR) |> VideoProbeResult::fromProbeOutput(...);
    }

    /** Runs the streaming command and returns its video's initialization and first media segment as one file. */
    private function stream(SegmentEncoder $encoder, string $source, QualityTier $tier, string $filters, ?SourceFrame $frame = null): string
    {
        $output = $this->directory . '/output';
        mkdir($output);
        $this->runMedia($encoder->buildStreamArgs(VideoSourceInput::file($source), $tier, $filters, $output, hasAudio: false, sourceFrame: $frame));
        $video = new PublishedPresentationReader()->read($output)?->track(MediaTrack::Video);
        self::assertNotNull($video);
        self::assertNotEmpty($video->segments);
        $published = $this->directory . '/published.mp4';
        file_put_contents($published, file_get_contents($output . '/' . $video->initFile) . file_get_contents($output . '/' . $video->segments[0]->file));

        return $published;
    }

    /**
     * @param list<string> $arguments the options before the file
     * @return array<string, mixed>
     */
    private function probe(string $path, array $arguments): array
    {
        return json_decode($this->runMedia(['/usr/bin/ffprobe', '-v', 'error', '-of', 'json', ...$arguments, $path]), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $arguments */
    private function runMedia(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(60);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());

        return $process->getOutput();
    }
}
