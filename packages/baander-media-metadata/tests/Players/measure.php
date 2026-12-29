<?php

declare(strict_types=1);

use Baander\MediaMetadata\Tests\Support\SpokenAudioFiles;
use Baander\MediaMetadata\Tests\Support\TimeMarks;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

/**
 * Measures how far a player lands from the place it was asked for, in files of one hour that say what time it is:
 *
 *   php packages/baander-media-metadata/tests/Players/measure.php <folder for the files> <player>...
 *
 * The players are chromium, firefox, webkit, mpv and media3. WebKit runs in the image that WEBKIT_IMAGE names, and
 * directly when it names none. Media3 needs an emulator or a device that adb sees, with the test app installed.
 * The table gives, for each file, the length that the player shows and the seconds by which what is heard at each
 * place lies after the requested place.
 */

const PLACES = [10.5, 600.5, 1234.5, 1999.5, 2750.5, 3400.5];
const ADDRESS = 'http://127.0.0.1:8397';

/** @param list<string> $command */
function run(array $command): string
{
    exec((array_map(escapeshellarg(...), $command) |> (static fn (array $words): string => implode(' ', $words))) . ' 2>&1', $output);

    return implode("\n", $output);
}

/** What a browser or Media3 reports, it reports on its own; only its complaints come back here. */
function listen(string $player, string $folder): string
{
    $files = implode(',', SpokenAudioFiles::hours());
    $places = implode(',', PLACES);
    $browser = ['node', __DIR__ . '/browsers.mjs', $player, ADDRESS, $files, $places];
    $image = getenv('WEBKIT_IMAGE');
    $root = dirname(__DIR__, 4);

    return match ($player) {
        'mpv' => listenToMpv($folder),
        'media3' => run(['adb', 'reverse', 'tcp:8397', 'tcp:8397']) . run([
            'adb', 'shell', 'am', 'instrument', '-w', '-e', 'class', 'app.baander.playback.SpokenAudioPlacesTest',
            '-e', 'address', ADDRESS, '-e', 'files', $files, '-e', 'places', $places,
            'app.baander.playback.test/androidx.test.runner.AndroidJUnitRunner',
        ]),
        'webkit' => run($image === false ? $browser : ['docker', 'run', '--rm', '--network', 'host', '-v', "$root:$root:ro", $image, ...$browser]),
        default => run($browser),
    };
}

/** mpv writes its sound to a file, with the options that the desktop app sets for a file of the server. */
function listenToMpv(string $folder): string
{
    foreach (SpokenAudioFiles::hours() as $file) {
        foreach (PLACES as $place) {
            $sound = "$folder/heard/mpv.wav";
            $words = run(['mpv', '--config=no', '--vid=no', '--cache=yes', '--term-playing-msg=length ${=duration}',
                '--ao=pcm', "--ao-pcm-file=$sound", "--start=$place", '--length=4', ADDRESS . '/' . $file]);
            $length = preg_match('/^length ([\d.]+)/m', $words, $match) === 1 ? $match[1] : 'none';
            run(['ffmpeg', '-v', 'error', '-y', '-i', $sound, '-ac', '1', '-ar', '48000', '-f', 'f32le', "$folder/heard/mpv~$file~$place~48000~$length"]);
            unlink($sound);
        }
    }

    return '';
}

/** @return array<string, array{length: string, misses: list<string>}> */
function misses(string $folder, string $player): array
{
    $result = [];
    foreach (SpokenAudioFiles::hours() as $file) {
        $result[$file] = ['length' => '', 'misses' => []];
        foreach (PLACES as $place) {
            $recording = glob("$folder/heard/$player~$file~$place~*")[0] ?? null;
            if ($recording === null) {
                $result[$file]['misses'][] = 'nothing';
                continue;
            }
            [, , , $rate, $length] = explode('~', basename($recording));
            $resample = sprintf('ffmpeg -v error -f f32le -ar %d -ac 1 -i %s -ar %d -f f32le -', $rate, escapeshellarg($recording), TimeMarks::RATE);
            $begin = TimeMarks::begin((string) shell_exec($resample));
            $result[$file]['length'] = $length;
            $result[$file]['misses'][] = $begin === null ? 'unclear' : sprintf('%+.1f', $begin - $place);
        }
    }

    return $result;
}

[, $folder] = $_SERVER['argv'];
$players = array_slice($_SERVER['argv'], 2);
if (!is_dir("$folder/heard")) {
    mkdir("$folder/heard", recursive: true);
}
new SpokenAudioFiles($folder)->writeHours();

$server = proc_open(
    [PHP_BINARY, '-S', substr(ADDRESS, 7), __DIR__ . '/serve.php'],
    [1 => ['file', "$folder/server.log", 'a'], 2 => ['file', "$folder/server.log", 'a']],
    $pipes,
    env_vars: [...getenv(), 'PHP_CLI_SERVER_WORKERS' => '16', 'SPOKEN_AUDIO_FILES' => $folder, 'SPOKEN_AUDIO_HEARD' => "$folder/heard"],
);
sleep(1);
try {
    foreach ($players as $player) {
        array_map(unlink(...), glob("$folder/heard/$player~*") ?: []);
        fwrite(STDERR, listen($player, $folder) . "\n");
        printf("\n%s\n\n| File | Length shown | Misses at %s |\n|---|---|---|\n", $player, implode(', ', PLACES));
        foreach (misses($folder, $player) as $file => $row) {
            printf("| %s | %s | %s |\n", $file, $row['length'], implode(', ', $row['misses']));
        }
    }
} finally {
    proc_terminate($server);
}
