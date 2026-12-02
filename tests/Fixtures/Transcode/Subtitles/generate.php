#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\DevQualification\Fixtures\Media\CommandLine;
use Baander\DevQualification\Fixtures\Media\IndentedJson;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Runtime\Requirements;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

const SUBTITLE_USAGE = 'Usage: php tests/Fixtures/Transcode/Subtitles/generate.php OUTPUT' . "\n"
    . 'Builds original eight-second subtitle media with PHP and FFmpeg.' . "\n";
const SUBTITLE_WINDOWS = [[1, 3], [5, 7]];
const SUBTITLE_WIDTH = 640;
const SUBTITLE_HEIGHT = 360;

function subtitleSegment(int $kind, string $payload, int $seconds): string
{
    return 'PG' . pack('NNCn', $seconds * 90000, 0, $kind, strlen($payload)) . $payload;
}

/** @return list<int> */
function subtitleRowWidths(int $band): array
{
    return [...array_fill(0, $band, 32), ...array_fill(0, $band, 64), ...array_fill(0, $band, 96)];
}

function subtitlePgs(): string
{
    // White 96x48 asymmetric staircase, positioned at (64, 54).
    $bitmap = '';
    foreach (subtitleRowWidths(16) as $count) {
        $padding = match (true) {
            $count === 32 => "\x00\x40" . chr(96 - $count),
            $count < 96 => "\x00" . chr(96 - $count),
            default => '',
        };
        $bitmap .= str_repeat("\x01", $count) . $padding . "\0\0";
    }
    $result = '';
    foreach (SUBTITLE_WINDOWS as $index => [$start, $end]) {
        $composition = pack('nnCnCCCC', SUBTITLE_WIDTH, SUBTITLE_HEIGHT, 0x10, $index * 2, 0x80, 0, 0, 1)
            . pack('nCCnn', 0, 0, 0, 64, 54);
        $result .= subtitleSegment(0x16, $composition, $start);
        $result .= subtitleSegment(0x17, pack('CCnnnn', 1, 0, 64, 54, 96, 48), $start);
        $result .= subtitleSegment(0x14, pack('C*', 0, 0, 0, 16, 128, 128, 0, 1, 235, 128, 128, 255), $start);
        $data = pack('nn', 96, 48) . $bitmap;
        $size = pack('N', strlen($data));
        $result .= subtitleSegment(0x15, pack('nCC', 0, 0, 0xC0) . substr($size, 1) . $data, $start);
        $result .= subtitleSegment(0x80, '', $start);
        $result .= subtitleSegment(0x16, pack('nnCnCCCC', SUBTITLE_WIDTH, SUBTITLE_HEIGHT, 0x10, $index * 2 + 1, 0, 0, 0, 0), $end);
        $result .= subtitleSegment(0x80, '', $end);
    }
    return $result;
}

/** DVD subtitle RLE encodes each field separately; each scanline ends on a byte. */
function subtitleDvdRow(int $count): string
{
    // A run code is three nibbles below 64 pixels and four from 64 on.
    $code = static fn(int $length, int $color): string => sprintf($length < 64 ? '%03x' : '%04x', $length * 4 + $color);
    $nibbles = $code($count, 1) . ($count < 96 ? $code(96 - $count, 0) : '');
    return hex2bin($nibbles . (strlen($nibbles) % 2 === 1 ? '0' : '')) ?: throw new LogicException('Invalid run code.');
}

/** @return array{string, list<int>} */
function subtitleDvd(): array
{
    $rows = array_map(subtitleDvdRow(...), subtitleRowWidths(8));
    $field = implode('', $rows);
    $pixels = $field . $field;
    $controlOffset = 4 + strlen($pixels);
    // Display area inclusive endpoints, palette entry 1 is opaque white.
    [$x1, $x2, $y1, $y2] = [64, 159, 54, 101];
    $coordinates = substr(pack('J', ($x1 << 36) | ($x2 << 24) | ($y1 << 12) | $y2), 2);
    $commands = "\x01\x03\x00\x10\x04\x00\xf0\x05" . $coordinates . "\x06" . pack('nn', 4, 4 + strlen($field)) . "\xff";
    $stopOffset = $controlOffset + 4 + strlen($commands);
    $control = pack('nn', 0, $stopOffset) . $commands
        . pack('nn', (int) round(2 * 90000 / 1024), $stopOffset) . "\x02\xff";
    $packet = pack('nn', $controlOffset + strlen($control), $controlOffset) . $pixels . $control;
    $output = '';
    $positions = [];
    foreach (SUBTITLE_WINDOWS as [$start]) {
        $positions[] = strlen($output);
        $pts = $start * 90000;
        $stamp = pack(
            'C*',
            0x21 | (($pts >> 29) & 0x0E),
            ($pts >> 22) & 0xFF,
            (($pts >> 14) & 0xFE) | 1,
            ($pts >> 7) & 0xFF,
            (($pts << 1) & 0xFE) | 1,
        );
        $payload = "\x80\x80\x05" . $stamp . "\x20" . $packet;
        // MPEG-2 program-stream pack followed by private_stream_1.
        $block = hex2bin('000001ba4400040004010189c3f8') . "\0\0\x01\xbd" . pack('n', strlen($payload)) . $payload;
        $padding = 2048 - strlen($block);
        $output .= $block . "\0\0\x01\xbe" . pack('n', $padding - 6) . str_repeat("\xff", $padding - 6);
    }
    return [$output, $positions];
}

function subtitleWrite(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException('Cannot write ' . $path . '.');
    }
}

function subtitleGenerate(EngineExecutor $executor, string $out): void
{
    if (!copy(__DIR__ . '/qualification.ttf', $out . '/qualification.ttf')) {
        throw new RuntimeException('Cannot copy the qualification font.');
    }
    $cues = [];
    $webVtt = [];
    $events = '';
    foreach (SUBTITLE_WINDOWS as $index => [$start, $end]) {
        $cues[] = sprintf("%d\n00:00:0%d,000 --> 00:00:0%d,000\nNATIVE MARK %d", $index + 1, $start, $end, $index + 1);
        $webVtt[] = sprintf("00:00:0%d.000 --> 00:00:0%d.000 line:80%%\nWEBVTT MARK %d", $start, $end, $index + 1);
        $events .= sprintf("Dialogue: 0,0:00:0%d.00,0:00:0%d.00,Sign,,0,0,0,,{\\pos(64,54)}\u{E000}\n", $start, $end);
    }
    subtitleWrite($out . '/qualification.en.srt', implode("\n\n", $cues) . "\n");
    subtitleWrite($out . '/qualification.en.forced.vtt', "WEBVTT\n\n" . implode("\n\n", $webVtt) . "\n");
    $header = "[Script Info]\nScriptType: v4.00+\nPlayResX: 640\nPlayResY: 360\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
        . "Style: Sign,Baander Qualification,60,&H0000FFFF,&H0000FFFF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,0,0,7,0,0,0,1\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
    subtitleWrite($out . '/qualification.en.sdh.ass', $header . $events);
    $legacyHeader = "[Script Info]\nScriptType: v4.00\nPlayResX: 640\nPlayResY: 360\n\n[V4 Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, TertiaryColour, BackColour, Bold, Italic, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, AlphaLevel, Encoding\n"
        . "Style: Sign,Baander Qualification,60,65280,65280,0,0,0,0,1,0,0,5,0,0,0,0,1\n\n"
        . "[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
    subtitleWrite($out . '/qualification.ssa', $legacyHeader . str_replace('Dialogue: 0,', 'Dialogue: Marked=0,', $events));
    subtitleWrite($out . '/qualification.sup', subtitlePgs());
    [$bitmap, $positions] = subtitleDvd();
    subtitleWrite($out . '/qualification.sub', $bitmap);
    $index = "# VobSub index file, v7 (do not modify this line!)\nsize: 640x360\n"
        . 'palette: 000000, 00ffff' . str_repeat(', 000000', 14) . "\nid: en, index: 0\n";
    foreach (SUBTITLE_WINDOWS as $window => [$start]) {
        $index .= sprintf("timestamp: 00:00:0%d:000, filepos: %09x\n", $start, $positions[$window]);
    }
    subtitleWrite($out . '/qualification.idx', $index);

    $command = ['ffmpeg', '-v', 'error', '-y', '-threads', '1', '-f', 'lavfi', '-i', 'color=c=0x182838:s=640x360:r=24:d=8',
        '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo'];
    $inputs = ['qualification.en.srt', 'qualification.en.sdh.ass', 'qualification.ssa', 'qualification.en.forced.vtt', 'qualification.sup', 'qualification.idx'];
    foreach ($inputs as $file) {
        if (str_ends_with($file, '.sup')) {
            array_push($command, '-itsoffset', '1');
        }
        array_push($command, '-i', $out . '/' . $file);
    }
    array_push($command, '-map', '0:v', '-map', '1:a');
    foreach (array_keys($inputs) as $input) {
        array_push($command, '-map', ($input + 2) . ':s');
    }
    $command = [...$command, '-c:v', 'libx264', '-preset', 'ultrafast', '-threads:v', '1', '-pix_fmt', 'yuv420p', '-g', '24',
        '-c:a', 'aac', '-c:s', 'copy', '-t', '8'];
    foreach (['Native SRT', 'Attached font ASS', 'Legacy SSA', 'Forced WebVTT', 'PGS staircase', 'VobSub staircase'] as $track => $title) {
        $disposition = match ($track) {
            3 => 'forced',
            1 => 'hearing_impaired',
            default => '0',
        };
        array_push($command, '-metadata:s:s:' . $track, 'language=eng', '-metadata:s:s:' . $track, 'title=' . $title, '-disposition:s:' . $track, $disposition);
    }
    $command = [...$command, '-attach', $out . '/qualification.ttf', '-metadata:s:t:0', 'mimetype=application/x-truetype-font',
        '-metadata:s:t:0', 'filename=qualification.ttf', $out . '/qualification.mkv'];
    $executor->run(new ProcessSpec($command));
    $executor->run(new ProcessSpec(['ffmpeg', '-v', 'error', '-y', '-i', $out . '/qualification.mkv', '-map', '0:v', '-map', '0:a',
        '-map', '0:s:0', '-c:v', 'copy', '-c:a', 'copy', '-c:s', 'mov_text', $out . '/qualification.mp4']));

    $files = [];
    foreach (scandir($out) ?: [] as $name) {
        if (!in_array(pathinfo($name, PATHINFO_EXTENSION), ['mkv', 'mp4', 'sup', 'idx'], true)) {
            continue;
        }
        $probe = $executor->run(new ProcessSpec(['ffprobe', '-v', 'error', '-show_streams', '-show_format', '-of', 'json', $out . '/' . $name]));
        $details = json_decode($probe->stdout, false, flags: JSON_THROW_ON_ERROR);
        if (!$details instanceof stdClass || !isset($details->format) || !$details->format instanceof stdClass) {
            throw new RuntimeException('FFprobe returned no format for ' . $name . '.');
        }
        $details->format->filename = basename($details->format->filename);
        $files[$name] = ['sha256' => hash_file('sha256', $out . '/' . $name), 'probe' => $details];
    }
    IndentedJson::write($out . '/inventory.json', [
        'license' => 'CC0-1.0',
        'canvas' => ['width' => SUBTITLE_WIDTH, 'height' => SUBTITLE_HEIGHT],
        'duration' => 8,
        'cueWindows' => SUBTITLE_WINDOWS,
        'nativeMarks' => ['NATIVE MARK 1', 'NATIVE MARK 2'],
        'bitmap' => ['x' => 64, 'y' => 54, 'width' => 96, 'height' => 48, 'rowWidths' => subtitleRowWidths(16),
            'pgsColor' => 'white', 'vobsubColor' => 'cyan'],
        'font' => ['family' => 'Baander Qualification', 'codepoint' => 'U+E000', 'position' => [64, 54], 'size' => 60,
            'assColor' => 'yellow', 'ssaColor' => 'green'],
        'files' => $files,
    ]);
}

try {
    $options = CommandLine::parse(array_slice($_SERVER['argv'], 1), ['output']);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . SUBTITLE_USAGE);
    exit(2);
}
$executor = null;
try {
    Requirements::check();
    $output = (string) $options['output'];
    if (!is_dir($output) && !mkdir($output, 0777, true)) {
        throw new RuntimeException('Cannot create ' . $output . '.');
    }
    $executor = new EngineExecutor(new ExecutionContext(getenv()));
    subtitleGenerate($executor, realpath($output) ?: throw new RuntimeException('Cannot resolve ' . $output . '.'));
    $status = 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    $executor?->close();
}
exit($status);
