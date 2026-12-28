<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\Port\Sound\SoundPicture;
use App\Transcode\Application\Port\Sound\SoundPictureException;
use App\Transcode\Application\Port\Sound\SoundPicturePort;

final readonly class SoundPictureAdapter implements SoundPicturePort
{
    private const int MAX_PARTS = 4;

    /** Songs often open quietly or with a single instrument. */
    private const int SKIPPED_SECONDS = 30;

    /** The filter draws 1024-sample windows for a picture of this height, and the scaler averages its rows into the bands. */
    private const int DRAWN_ROWS = 512;

    private const string GRAPH = '[0:%s]aformat=sample_fmts=fltp:sample_rates=22050:channel_layouts=mono,'
        . 'showspectrumpic=s=%dx%d:legend=0:mode=combined:color=intensity:scale=log:fscale=log:win_func=hann:start=40:stop=11000,'
        . 'format=gray,scale=%d:%d:flags=area[picture]';

    public function __construct(private string $ffmpegPath = '/usr/bin/ffmpeg')
    {
    }

    public function draw(string $path, ?int $streamIndex, ?float $seconds): SoundPicture
    {
        [$from, $duration] = self::window($seconds);
        $columns = (int) round($duration * SoundPicture::COLUMNS_PER_PART / SoundPicture::SECONDS_PER_PART);
        $result = ProcessExecutor::exec([
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-loglevel', 'error', '-threads', '1',
            '-ss', sprintf('%.3f', $from), '-t', sprintf('%.3f', $duration),
            ...FFmpegArguments::inputClause($path, FFmpegInputKind::LibraryAudio),
            '-filter_complex_threads', '1',
            '-filter_complex', sprintf(self::GRAPH, $streamIndex ?? 'a:0', $columns, self::DRAWN_ROWS, $columns, SoundPicture::BANDS),
            '-map', '[picture]', '-f', 'rawvideo', 'pipe:1',
        ], 60);
        if ($result['code'] !== 0) {
            throw new SoundPictureException('The sound picture failed: ' . $result['error'], SourceDecodeFailure::matches($result['code'], $result['error']));
        }
        if (strlen($result['output']) !== $columns * SoundPicture::BANDS) {
            throw new SoundPictureException('The file holds no audio where its length says.', true);
        }

        return new SoundPicture($result['output']);
    }

    /** @return array{float, float} the start and the duration, in seconds */
    private static function window(?float $seconds): array
    {
        $parts = intdiv((int) ($seconds ?? 0) - self::SKIPPED_SECONDS, SoundPicture::SECONDS_PER_PART);
        if ($parts >= 1) {
            return [self::SKIPPED_SECONDS, min($parts, self::MAX_PARTS) * SoundPicture::SECONDS_PER_PART];
        }

        return [0, min($seconds ?? SoundPicture::SECONDS_PER_PART, SoundPicture::SECONDS_PER_PART)];
    }
}
