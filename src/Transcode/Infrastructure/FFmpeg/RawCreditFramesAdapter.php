<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\Port\Outro\RawCreditFrame;
use App\Transcode\Application\Port\Outro\CreditFrameExtractionException;
use App\Transcode\Application\Port\Outro\RawCreditFramesPort;
use InvalidArgumentException;
use RuntimeException;

final readonly class RawCreditFramesAdapter implements RawCreditFramesPort
{
    public const int WIDTH = 320;
    public const int HEIGHT = 180;
    public const int STEP_MS = 500;
    public const int MAX_DURATION_MS = 60_000;
    // Sixteen frames fit the native execution protocol's 1 MiB stdout limit.
    private const int PROCESS_WINDOW_MS = 8_000;
    private const int FRAME_BYTES = self::WIDTH * self::HEIGHT;

    public function __construct(private string $ffmpegPath = '/usr/bin/ffmpeg')
    {
    }

    public function extract(
        string $path,
        int $startMs,
        int $durationMs,
        float $sourceTimestampOrigin = 0.0,
        ?callable $continue = null,
    ): array {
        if ($startMs < 0 || $durationMs < 1 || $durationMs > self::MAX_DURATION_MS || $startMs > PHP_INT_MAX - $durationMs || !is_finite($sourceTimestampOrigin)) {
            throw new InvalidArgumentException('Invalid credit-frame extraction window.');
        }

        $frames = [];
        for ($offset = 0; $offset < $durationMs; $offset += self::PROCESS_WINDOW_MS) {
            if ($continue !== null && !$continue()) {
                throw new RuntimeException('Credit-frame extraction stopped.');
            }
            $windowDuration = min(self::PROCESS_WINDOW_MS, $durationMs - $offset);
            $windowStart = $startMs + $offset;
            $maximumFrames = (int) ceil($windowDuration / self::STEP_MS);
            $command = [$this->ffmpegPath, '-nostdin', '-hide_banner', '-loglevel', 'error', '-threads', '1'];
            array_push($command, '-seek_timestamp', '1', '-ss', sprintf('%.6f', $sourceTimestampOrigin + $windowStart / 1000));
            array_push($command, ...FFmpegArguments::inputClause($path, FFmpegInputKind::LibraryVideo));
            array_push(
                $command,
                '-t',
                sprintf('%.6f', $windowDuration / 1000),
                '-map',
                '0:v:0',
                '-an',
                '-sn',
                '-dn',
                '-vf',
                'setpts=PTS-STARTPTS,fps=2:start_time=0,scale=320:180:force_original_aspect_ratio=decrease,pad=320:180:(ow-iw)/2:(oh-ih)/2:black,format=gray',
                '-frames:v',
                (string) $maximumFrames,
                '-pix_fmt',
                'gray',
                '-f',
                'rawvideo',
                'pipe:1',
            );
            $result = ProcessExecutor::exec($command, 30, $continue);
            if ($result['code'] !== 0) {
                throw new CreditFrameExtractionException('Credit-frame extraction failed: ' . $result['error'], sourceFailure: SourceDecodeFailure::matches($result['code'], $result['error']));
            }
            $bytes = strlen($result['output']);
            if ($bytes % self::FRAME_BYTES !== 0 || $bytes > $maximumFrames * self::FRAME_BYTES) {
                throw new RuntimeException('Credit-frame output is incomplete or exceeds its window bound.');
            }
            for ($index = 0; $index < intdiv($bytes, self::FRAME_BYTES); ++$index) {
                $frames[] = new RawCreditFrame(
                    positionMs: $windowStart + $index * self::STEP_MS,
                    pixels: substr($result['output'], $index * self::FRAME_BYTES, self::FRAME_BYTES),
                );
            }
        }

        return $frames;
    }
}
