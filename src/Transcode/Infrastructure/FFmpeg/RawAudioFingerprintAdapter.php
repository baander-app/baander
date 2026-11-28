<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\Port\Intro\RawAudioFingerprint;
use App\Transcode\Application\Port\Intro\RawAudioFingerprintPort;
use InvalidArgumentException;
use App\Transcode\Application\Port\Intro\AudioFingerprintExtractionException;

final readonly class RawAudioFingerprintAdapter implements RawAudioFingerprintPort
{
    public const string VERSION = 'chromaprint-algorithm-1-v1';
    // Algorithm 1: 4096 samples per frame, 1365 sample hop, 11025 Hz, 16-frame filter.
    public const float STEP_MS = 1365 / 11025 * 1000;
    public const float CONTEXT_MS = (4096 + 15 * 1365) / 11025 * 1000;

    public function __construct(private string $ffmpegPath = '/usr/bin/ffmpeg')
    {
    }

    public function extract(
        string $path,
        int $streamIndex,
        int $startMs,
        int $durationMs,
        float $sourceTimestampOrigin = 0.0,
        ?callable $continue = null,
    ): RawAudioFingerprint {
        if ($streamIndex < 0 || $startMs < 0 || $durationMs < 1 || $durationMs > 180_000 || !is_finite($sourceTimestampOrigin)) {
            throw new InvalidArgumentException('Invalid fingerprint window.');
        }

        $command = [$this->ffmpegPath, '-nostdin', '-hide_banner', '-loglevel', 'error', '-threads', '1'];
        // Absolute input seeking preserves the probe's file timeline even with a nonzero origin.
        array_push($command, '-seek_timestamp', '1', '-ss', sprintf('%.6f', $sourceTimestampOrigin + $startMs / 1000));
        array_push($command, ...FFmpegArguments::inputClause($path, FFmpegInputKind::LibraryVideo));
        array_push(
            $command,
            '-t',
            sprintf('%.6f', $durationMs / 1000),
            '-map',
            '0:' . $streamIndex,
            '-vn',
            '-sn',
            '-dn',
            '-ac',
            '1',
            '-ar',
            '11025',
            '-f',
            'chromaprint',
            '-algorithm',
            '1',
            '-fp_format',
            'raw',
            'pipe:1',
        );
        $result = ProcessExecutor::exec($command, 30, $continue);
        if ($result['code'] !== 0) {
            throw new AudioFingerprintExtractionException('Audio fingerprint extraction failed: ' . $result['error'], sourceFailure: SourceDecodeFailure::matches($result['code'], $result['error']));
        }
        if (strlen($result['output']) % 4 !== 0 || strlen($result['output']) > 6000) {
            throw new AudioFingerprintExtractionException('Audio fingerprint output is incomplete or exceeds its window bound.');
        }

        return new RawAudioFingerprint(
            array_values(unpack('V*', $result['output']) ?: []),
            self::STEP_MS,
            self::CONTEXT_MS,
            self::VERSION,
        );
    }
}
