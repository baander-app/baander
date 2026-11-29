<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @return array<string, mixed> */
function generateRecoveryMovie(string $output, string $scratch): array
{
    if (!is_dir($scratch) && !mkdir($scratch, 0700, true)) {
        throw new RuntimeException('Cannot create recovery fixture scratch directory.');
    }
    $loop = $scratch . '/recovery-loop.mkv';
    $subtitle = $scratch . '/recovery.sup';
    try {
        $bitmap = recoveryBitmapCue();
        if (file_put_contents($subtitle, $bitmap) !== strlen($bitmap)) {
            throw new RuntimeException('Cannot write recovery bitmap cue.');
        }
        $video = new Process([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-filter_threads', '1', '-f', 'lavfi', '-i',
            'testsrc2=size=3840x2160:rate=24:duration=16',
            '-vf', "drawbox=x=0:y=0:w=192:h=192:color=blue:t=fill:enable='lt(t,8)',"
                . "drawbox=x=0:y=0:w=192:h=192:color=red:t=fill:enable='gte(t,8)',"
                . 'drawbox=x=384:y=216:w=576:h=288:color=black:t=fill,'
                . 'setparams=colorspace=bt709:color_primaries=bt709:color_trc=bt709',
            '-an', '-c:v', 'libx265', '-preset', 'ultrafast', '-crf', '32',
            '-x265-params', 'pools=2:frame-threads=1:log-level=error:keyint=48:min-keyint=48:scenecut=0',
            '-pix_fmt', 'yuv420p', $loop,
        ], timeout: 140);
        $video->mustRun();
        $movie = new Process([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-stream_loop', '59', '-i', $loop,
            '-f', 'lavfi', '-i',
            "aevalsrc='0.12*sin(2*PI*if(lt(mod(t,16),8),440,880)*t)':s=48000",
            // The SUP demuxer rebases its first cue to zero.
            '-itsoffset', '904', '-i', $subtitle,
            '-map', '0:v:0', '-map', '1:a:0', '-map', '2:s:0',
            '-t', '960', '-c:v', 'copy', '-c:a', 'aac', '-b:a', '96k',
            '-c:s', 'copy', '-metadata:s:a:0', 'language=eng',
            '-metadata:s:a:0', 'title=Recovery tone', '-disposition:a:0', 'default',
            '-metadata:s:s:0', 'language=eng', '-metadata:s:s:0', 'title=Recovery PGS',
            '-disposition:s:0', '0', $output,
        ], timeout: 140);
        $movie->mustRun();
    } finally {
        foreach ([$loop, $subtitle] as $temporary) {
            if (is_file($temporary) && !unlink($temporary)) {
                throw new RuntimeException('Cannot remove recovery fixture scratch file.');
            }
        }
    }

    return [
        'duration' => 960,
        'seekTarget' => 905,
        'backTarget' => 5,
        'cueStart' => 904,
        'cueEnd' => 930,
        'subtitleKey' => 's2',
        'subtitleLabel' => 'Recovery PGS',
        'audioFrequencyHz' => 880,
        'marker' => [
            'periodSeconds' => 16,
            'switchSeconds' => 8,
            'blueHz' => 440,
            'redHz' => 880,
            'sampleX' => 32,
            'sampleY' => 32,
        ],
        'subtitle' => [
            'color' => 'white',
            'x' => 384,
            'y' => 216,
            'width' => 576,
            'height' => 288,
            'rowWidths' => [192, 384, 576],
        ],
    ];
}

function recoveryPgsSegment(int $kind, string $payload, int $seconds): string
{
    return 'PG' . pack('NNCn', $seconds * 90_000, 0, $kind, strlen($payload)) . $payload;
}

function recoveryBitmapCue(): string
{
    $bitmap = '';
    foreach ([192, 384, 576] as $count) {
        $remaining = 576 - $count;
        $tail = $remaining === 0 ? '' : "\0" . pack('CC', 0x40 | ($remaining >> 8), $remaining & 255);
        $bitmap .= str_repeat(str_repeat("\1", $count) . $tail . "\0\0", 96);
    }
    $composition = pack('nnCnCCCC', 3840, 2160, 0x10, 0, 0x80, 0, 0, 1)
        . pack('nCCnn', 0, 0, 0, 384, 216);
    $result = recoveryPgsSegment(0x16, $composition, 904);
    $result .= recoveryPgsSegment(0x17, pack('CCnnnn', 1, 0, 384, 216, 576, 288), 904);
    $result .= recoveryPgsSegment(0x14, "\x00\x00\x00\x10\x80\x80\x00\x01\xeb\x80\x80\xff", 904);
    $data = pack('nn', 576, 288) . $bitmap;
    $result .= recoveryPgsSegment(0x15, pack('nCC', 0, 0, 0x80)
        . substr(pack('N', strlen($data)), 1) . substr($data, 0, 60_000), 904);
    $remaining = substr($data, 60_000);
    // PGS object data may span multiple segments with a 16-bit payload length.
    while (strlen($remaining) > 60_000) {
        $result .= recoveryPgsSegment(0x15, pack('nCC', 0, 0, 0) . substr($remaining, 0, 60_000), 904);
        $remaining = substr($remaining, 60_000);
    }
    $result .= recoveryPgsSegment(0x15, pack('nCC', 0, 0, 0x40) . $remaining, 904);
    $result .= recoveryPgsSegment(0x80, '', 904);
    $result .= recoveryPgsSegment(0x16, pack('nnCnCCCC', 3840, 2160, 0x10, 1, 0, 0, 0, 0), 930);

    return $result . recoveryPgsSegment(0x80, '', 930);
}

if ($argc !== 3) {
    throw new InvalidArgumentException('Usage: php generate-recovery.php OUTPUT SCRATCH');
}
echo json_encode(generateRecoveryMovie($argv[1], $argv[2]), JSON_THROW_ON_ERROR) . "\n";
