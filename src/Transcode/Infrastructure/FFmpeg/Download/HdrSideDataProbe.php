<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use JsonException;
use RuntimeException;

/**
 * Reads the side data of a source's video stream and of its first frame with one ffprobe: the Dolby
 * Vision configuration record, mastering display and content light metadata, which a container
 * states for the stream or an HEVC stream carries in its frames' SEI messages, the display matrix and
 * the sample aspect ratio. Of these the library probe reads only the stream's own profile and matrix.
 */
final readonly class HdrSideDataProbe
{
    private const int TIMEOUT_SECONDS = 120;

    public function __construct(private string $ffprobePath = '/usr/bin/ffprobe')
    {
    }

    public function probe(VideoSourceInput $source): SourcePicture
    {
        $command = [
            $this->ffprobePath, '-v', 'error', '-select_streams', 'V:0', '-read_intervals', '%+#1',
            '-show_entries', 'stream=sample_aspect_ratio:stream_side_data:frame_side_data=side_data_type,rotation',
            '-of', 'json',
            ...FFmpegArguments::videoSourceClause($source),
        ];
        $result = ProcessExecutor::exec(DiscInputConfinement::command($command, $source), self::TIMEOUT_SECONDS);
        if ($result['code'] !== 0) {
            throw new RuntimeException('The source\'s side data could not be read: ' . trim($result['error']));
        }
        try {
            $probe = json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('ffprobe wrote unreadable side data.', previous: $exception);
        }

        return self::picture(is_array($probe) ? $probe : []);
    }

    /** @param array<mixed> $probe ffprobe's JSON */
    public static function picture(array $probe): SourcePicture
    {
        $stream = $probe['streams'][0] ?? [];
        $sideData = [...($stream['side_data_list'] ?? []), ...($probe['frames'][0]['side_data_list'] ?? [])];
        $types = array_column($sideData, 'side_data_type');
        $dovi = array_find($sideData, static fn (mixed $data): bool => is_array($data) && ($data['side_data_type'] ?? null) === 'DOVI configuration record');
        $sar = preg_match('/\A(\d+):(\d+)\z/', (string) ($stream['sample_aspect_ratio'] ?? ''), $ratio) === 1 && (int) $ratio[1] > 0 && (int) $ratio[2] > 0
            ? [(int) $ratio[1], (int) $ratio[2]]
            : [1, 1];
        // FFmpeg turns a frame by its own display matrix, which a frame without one takes from the stream.
        $quarterTurn = VideoProbeResult::rotationIn($sideData) |> VideoProbeResult::isQuarterTurn(...);
        $probedTurn = VideoProbeResult::rotationIn($stream['side_data_list'] ?? null) |> VideoProbeResult::isQuarterTurn(...);

        return new SourcePicture(
            $sar[$quarterTurn ? 1 : 0],
            $sar[$quarterTurn ? 0 : 1],
            is_array($dovi) && is_numeric($dovi['dv_profile'] ?? null) ? (int) $dovi['dv_profile'] : null,
            in_array('Mastering display metadata', $types, true),
            in_array('Content light level metadata', $types, true),
            $quarterTurn !== $probedTurn,
        );
    }
}
