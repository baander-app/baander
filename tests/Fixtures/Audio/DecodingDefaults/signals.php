#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Test signals for the audio decoding defaults and the measures taken on their decodes.
 * SET is full (the note's files, the default) or short (the FFmpeg image's smoke fixtures).
 *
 *   php signals.php mps-source OUT.f32 [SET]
 *       Six channels L R C LFE Ls Rs at 48 kHz, 3 s long in the full set and 1 s in the
 *       short one: a bed tone of amplitude 0.05 per channel and, in every channel but the
 *       LFE, a 256-sample Hann-windowed 2 kHz burst of amplitude 0.5 at the set's marks,
 *       the second 2,500 samples before the end.
 *   php signals.php unknown-tag-wav IN.aac OUT.wav
 *       Wraps an ADTS stream in a WAVE file with format tag 0x1601, which FFmpeg 8.1 maps
 *       to no codec, so ffprobe prints no codec_name for it.
 *   php signals.php slots FILE.f32 CHANNELS LABELS SOURCES [SET]
 *       For each output channel of an interleaved float32 decode, the source channels
 *       found in it and their level against the source (see SIGNALS_TONES).
 *   php signals.php markers FILE.f32 CHANNELS [SET]
 *       The samples per channel, the first sample above 0.01 and where the two bursts of
 *       mps-source land, against their place in the source itself.
 *
 * The layout sources are FFmpeg aevalsrc signals in which source channel k carries a sine
 * at SIGNALS_TONES[k][0] Hz with peak amplitude SIGNALS_TONES[k][1]; generate.sh writes the
 * same expressions.
 */

const SIGNALS_USAGE = 'Usage: php signals.php mps-source OUT.f32 [SET] | unknown-tag-wav IN.aac OUT.wav'
    . ' | slots FILE.f32 CHANNELS LABELS SOURCES [SET] | markers FILE.f32 CHANNELS [SET]';
const SIGNALS_RATE = 48000;
const SIGNALS_TONES = [
    [250.0, 0.5], [330.0, 0.353973], [440.0, 0.250594], [60.0, 0.177407],
    [550.0, 0.125594], [660.0, 0.088914], [770.0, 0.062946], [880.0, 0.044563],
];
const SIGNALS_BURST = 256;
const SIGNALS_MPS_BED = [250.0, 330.0, 440.0, 60.0, 550.0, 660.0];
const SIGNALS_MPS_LFE = 3;
/*
 * Per set: the length of the surround source, where its bursts start, the burst centres
 * signalsMarkers() measures on that source itself, and the stretch of a layout decode,
 * as a start and a length in seconds, that signalsSlots() reads. Each stretch holds whole
 * periods of every tone and lies inside the decode of a layout source of the set's length.
 */
const SIGNALS_SETS = [
    'full' => ['length' => 144000, 'marks' => [24000, 141500], 'centres' => [24115, 141623], 'slots' => [1.0, 0.5]],
    'short' => ['length' => 48000, 'marks' => [12000, 45500], 'centres' => [12123, 45623], 'slots' => [0.15, 0.2]],
];

function signalsRead(string $path, int $offset = 0, ?int $length = null): string
{
    $bytes = file_get_contents($path, false, null, $offset, $length);
    return $bytes === false ? throw new RuntimeException('Cannot read ' . $path . '.') : $bytes;
}

function signalsWrite(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException('Cannot write ' . $path . '.');
    }
}

/**
 * Interleaved little-endian float32 samples, whole frames only.
 *
 * @return list<float>
 */
function signalsReadF32(string $path, int $channels, int $firstFrame = 0, ?int $frames = null): array
{
    $frameBytes = 4 * $channels;
    $raw = signalsRead($path, $firstFrame * $frameBytes, $frames === null ? null : $frames * $frameBytes);
    $whole = intdiv(strlen($raw), $frameBytes) * $frameBytes;
    if ($whole === 0) {
        return [];
    }
    $samples = unpack('g*', substr($raw, 0, $whole));
    return $samples === false ? throw new RuntimeException('Cannot unpack ' . $path . '.') : array_values($samples);
}

function signalsBurst(int $offset): float
{
    $window = 0.5 - 0.5 * cos(2 * M_PI * ($offset + 0.5) / SIGNALS_BURST);
    return 0.5 * $window * sin(2 * M_PI * 2000 * $offset / SIGNALS_RATE);
}

/**
 * @return array{length: int, marks: list<int>, centres: list<int>, slots: list<float>}
 */
function signalsSet(string $name): array
{
    return SIGNALS_SETS[$name] ?? throw new InvalidArgumentException('SET must be full or short.');
}

function signalsMpsSource(string $out, string $set): void
{
    ['length' => $length, 'marks' => $marks] = signalsSet($set);
    $packed = '';
    for ($n = 0; $n < $length; $n++) {
        foreach (SIGNALS_MPS_BED as $channel => $bed) {
            $x = 0.05 * sin(2 * M_PI * $bed * $n / SIGNALS_RATE);
            foreach ($channel === SIGNALS_MPS_LFE ? [] : $marks as $mark) {
                if ($mark <= $n && $n < $mark + SIGNALS_BURST) {
                    $x += signalsBurst($n - $mark);
                }
            }
            $packed .= pack('g', $x);
        }
    }
    signalsWrite($out, $packed);
}

function signalsUnknownTagWav(string $adts, string $out): void
{
    $data = signalsRead($adts);
    $format = pack('vvVVvv', 0x1601, 2, SIGNALS_RATE, 16000, 1, 0);
    $body = 'WAVEfmt ' . pack('V', strlen($format)) . $format . 'data' . pack('V', strlen($data)) . $data;
    signalsWrite($out, 'RIFF' . pack('V', strlen($body)) . $body);
}

/**
 * The peak amplitude of one frequency in a signal, from its correlation with a cosine and
 * a sine over whole periods.
 *
 * @param list<float> $samples
 */
function signalsAmplitude(array $samples, float $frequency): float
{
    $cosine = 0.0;
    $sine = 0.0;
    $step = 2 * M_PI * $frequency / SIGNALS_RATE;
    foreach ($samples as $n => $x) {
        $cosine += $x * cos($step * $n);
        $sine += $x * sin($step * $n);
    }
    return 2 * hypot($cosine, $sine) / count($samples);
}

function signalsSlots(string $path, int $channels, string $labels, string $sources, string $set): string
{
    [$start, $length] = signalsSet($set)['slots'];
    $pcm = signalsReadF32($path, $channels, (int) round($start * SIGNALS_RATE), (int) round($length * SIGNALS_RATE));
    $labelList = $labels === '' ? [] : explode(',', $labels);
    $lines = '';
    for ($slot = 0; $slot < $channels; $slot++) {
        $segment = [];
        for ($index = $slot; $index < count($pcm); $index += $channels) {
            $segment[] = $pcm[$index];
        }
        $found = [];
        foreach (explode(',', $sources) as $k => $name) {
            [$frequency, $amplitude] = SIGNALS_TONES[$k];
            $level = signalsAmplitude($segment, $frequency);
            $relative = $level > 0 ? 20 * log10($level / $amplitude) : -200.0;
            if ($relative > -40) {
                $found[] = sprintf('%s %+.1f dB', $name, $relative);
            }
        }
        $lines .= sprintf(
            "  channel %d labelled %4s: %s\n",
            $slot,
            $labelList[$slot] ?? '#' . $slot,
            $found === [] ? 'silence' : implode(', ', $found),
        );
    }
    return $lines;
}

/**
 * Prefix sums of the first difference's energy over all channels, which favours the 2 kHz
 * bursts over the bed tones by about 30 dB.
 *
 * @param list<float> $pcm
 * @return list<float>
 */
function signalsDifferenceEnergy(array $pcm, int $channels, int $frames): array
{
    $total = [0.0];
    for ($n = 0; $n < $frames; $n++) {
        $energy = 0.0;
        for ($channel = 0; $n > 0 && $channel < $channels; $channel++) {
            $energy += ($pcm[$n * $channels + $channel] - $pcm[($n - 1) * $channels + $channel]) ** 2;
        }
        $total[] = $total[$n] + $energy;
    }
    return $total;
}

/**
 * The energy of signalsDifferenceEnergy() averaged over 256 samples around a point.
 *
 * @param list<float> $total
 */
function signalsEnvelope(array $total, int $frames, int $n): float
{
    return ($total[min($frames, $n + 128)] - $total[max(0, $n - 128)]) / 256;
}

/**
 * The first point of greatest energy in [low, high), with that energy.
 *
 * @param list<float> $total
 * @return array{int|null, float}
 */
function signalsPeak(array $total, int $frames, int $low, int $high): array
{
    $best = null;
    $bestEnergy = 0.0;
    for ($n = max(0, $low); $n < min($frames, $high); $n++) {
        $energy = signalsEnvelope($total, $frames, $n);
        if ($best === null || $energy > $bestEnergy) {
            [$best, $bestEnergy] = [$n, $energy];
        }
    }
    return [$best, $bestEnergy];
}

function signalsMarkers(string $path, int $channels, string $set): string
{
    ['marks' => $marks, 'centres' => $centres] = signalsSet($set);
    $pcm = signalsReadF32($path, $channels);
    $frames = intdiv(count($pcm), $channels);
    $first = 'none';
    foreach ($pcm as $index => $x) {
        if (abs($x) > 0.01) {
            $first = (string) intdiv($index, $channels);
            break;
        }
    }
    $total = signalsDifferenceEnergy($pcm, $channels, $frames);
    [$firstBurst, $firstEnergy] = signalsPeak($total, $frames, $marks[0] - 1000, $marks[0] + 7000);
    [$secondBurst, $secondEnergy] = signalsPeak($total, $frames, $marks[1] - 11500, $frames);
    if ($firstBurst === null) {
        throw new RuntimeException($path . ' holds no samples where the first burst belongs.');
    }
    $relative = $firstEnergy > 0 ? 10 * log10(max($secondEnergy, 1e-30) / $firstEnergy) : -300.0;
    $lines = sprintf("  %d samples x %d channels, first sample above 0.01 at %s\n", $frames, $channels, $first)
        . sprintf("  first burst at %d, %+d samples against the source\n", $firstBurst, $firstBurst - $centres[0]);
    if ($secondBurst === null || $relative < -20) {
        return $lines . sprintf("  second burst absent (strongest point %.1f dB against the first burst)\n", $relative);
    }
    return $lines . sprintf(
        "  second burst at %d, %+d samples against the source, %+.1f dB\n",
        $secondBurst,
        $secondBurst - $centres[1],
        $relative,
    );
}

/** @param list<string> $arguments */
function signalsArgument(array $arguments, int $index): string
{
    return $arguments[$index] ?? throw new InvalidArgumentException(SIGNALS_USAGE);
}

/** @param list<string> $arguments */
function signalsChannels(array $arguments, int $index): int
{
    $channels = filter_var(signalsArgument($arguments, $index), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return is_int($channels) ? $channels : throw new InvalidArgumentException('CHANNELS must be a positive integer.');
}

/** @param list<string> $arguments */
function signalsRun(array $arguments): void
{
    switch ($arguments[0] ?? '') {
        case 'mps-source':
            signalsMpsSource(signalsArgument($arguments, 1), $arguments[2] ?? 'full');
            break;
        case 'unknown-tag-wav':
            signalsUnknownTagWav(signalsArgument($arguments, 1), signalsArgument($arguments, 2));
            break;
        case 'slots':
            echo signalsSlots(
                signalsArgument($arguments, 1),
                signalsChannels($arguments, 2),
                signalsArgument($arguments, 3),
                signalsArgument($arguments, 4),
                $arguments[5] ?? 'full',
            );
            break;
        case 'markers':
            echo signalsMarkers(signalsArgument($arguments, 1), signalsChannels($arguments, 2), $arguments[3] ?? 'full');
            break;
        default:
            throw new InvalidArgumentException(SIGNALS_USAGE);
    }
}

try {
    signalsRun(array_slice($argv ?? [], 1));
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(2);
}
