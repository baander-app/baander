<?php

declare(strict_types=1);

/**
 * Learns the weights of the sound measure from the FMA dataset (https://github.com/mdeff/fma) and
 * writes them to SoundWeights.php. docs/verification/similar-sound.md has the steps and the result.
 *
 *   php scripts/sound/learn.php features <directory of clips> <worker> <workers> > features.<worker>
 *   php scripts/sound/learn.php weights <tracks.csv> <features file>...
 */

use App\Recommendation\Domain\Sound\SoundFeatures;
use App\Recommendation\Domain\Sound\SoundMeasure;
use App\Transcode\Application\Port\Sound\SoundPicture;
use App\Transcode\Infrastructure\FFmpeg\SoundPictureAdapter;
use Random\Engine\Mt19937;
use Random\Randomizer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const WEIGHTS_FILE = __DIR__ . '/../../src/Recommendation/Domain/Sound/SoundWeights.php';

/** The eight genres every clip has one of. The finer ones among a clip's genres are the teachers too. */
const TOP_GENRES = [2, 10, 12, 15, 17, 21, 38, 1235];
const FEWEST_CLIPS_PER_GENRE = 80;

/** How far the features' joint spread is drawn toward independence, against chance relations in it. */
const SHRINKAGE = 0.1;

/** A direction that tells genres apart no better than this share of the spread within them counts half. */
const HALF_WEIGHT_AT = 0.1;
const NEIGHBOURS = 15;

match ($argv[1] ?? null) {
    'features' => describe($argv[2], (int) $argv[3], (int) $argv[4]),
    'weights' => learn($argv[2], array_slice($argv, 3)),
    default => throw new InvalidArgumentException('Name "features" or "weights".'),
};

function describe(string $directory, int $worker, int $workers): void
{
    $files = iterator_to_array(new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)), '/\.mp3$/'), false)
        |> (static fn(array $files): array => array_map(strval(...), $files));
    sort($files);
    $painter = new SoundPictureAdapter();
    foreach ($files as $index => $file) {
        if ($index % $workers !== $worker) {
            continue;
        }
        try {
            $features = SoundFeatures::of($painter->draw($file, null, 30.0)->levels, SoundPicture::BANDS, SoundPicture::COLUMNS_PER_PART);
        } catch (RuntimeException|InvalidArgumentException $error) {
            fwrite(STDERR, basename($file) . ': ' . trim($error->getMessage()) . "\n");
            continue;
        }
        echo json_encode(['track' => (int) basename($file, '.mp3'), 'features' => $features], JSON_THROW_ON_ERROR), "\n";
    }
}

/** @param list<string> $featureFiles */
function learn(string $tracksFile, array $featureFiles): void
{
    $tracks = tracks($tracksFile);
    $training = $unseen = [];
    foreach ($featureFiles as $file) {
        foreach (new SplFileObject($file) as $line) {
            if (trim((string) $line) === '') {
                continue;
            }
            $row = json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR);
            $track = $tracks[$row['track']] + ['features' => $row['features']];
            $track['training'] ? $training[] = $track : $unseen[] = $track;
        }
    }

    writeWeights($training);
    foreach ($unseen as &$track) {
        $track['sound'] = SoundMeasure::measure($track['features']);
    }
    unset($track);
    printf("Learned from %d clips, tried on %d clips of other artists.\n", count($training), count($unseen));
    report($unseen);
}

/** @return array<int, array{genre: string, artist: string, training: bool, genres: list<int>}> */
function tracks(string $file): array
{
    $csv = fopen($file, 'r');
    [$groups, $names] = [fgetcsv($csv, escape: ''), fgetcsv($csv, escape: '')];
    fgetcsv($csv, escape: '');
    $column = static fn(string $group, string $name): int => array_find_key($names, static fn(string $candidate, int $index): bool => $candidate === $name && $groups[$index] === $group);
    [$genre, $artist, $split, $genres] = [$column('track', 'genre_top'), $column('artist', 'id'), $column('set', 'split'), $column('track', 'genres_all')];
    $tracks = [];
    while (($row = fgetcsv($csv, escape: '')) !== false) {
        $tracks[(int) $row[0]] = [
            'genre' => $row[$genre],
            'artist' => $row[$artist],
            'training' => $row[$split] === 'training',
            'genres' => trim($row[$genres], '[]')
                |> (static fn(string $list): array => explode(', ', $list))
                |> (static fn(array $ids): array => array_map(intval(...), $ids)),
        ];
    }

    return $tracks;
}

/**
 * Linear discriminant analysis: the directions along which genres lie apart, in the space where the
 * spread inside a genre is the same in every direction.
 *
 * @param list<array{genres: list<int>, features: list<float>}> $clips
 */
function writeWeights(array $clips): void
{
    $size = SoundFeatures::COUNT;
    $means = $deviations = [];
    for ($index = 0; $index < $size; $index++) {
        $values = array_map(static fn(array $clip): float => $clip['features'][$index], $clips);
        $means[] = $mean = array_sum($values) / count($values);
        $deviations[] = sqrt(array_sum(array_map(static fn(float $value): float => ($value - $mean) ** 2, $values)) / count($values));
    }
    $genres = [];
    foreach ($clips as $clip) {
        $scaled = array_map(static fn(float $value, float $mean, float $deviation): float => max(-4.0, min(4.0, ($value - $mean) / $deviation)), $clip['features'], $means, $deviations);
        foreach ($clip['genres'] as $genre) {
            $genres[$genre][] = $scaled;
        }
    }
    $genres = array_filter($genres, static fn(array $members): bool => count($members) >= FEWEST_CLIPS_PER_GENRE);
    $total = array_sum(array_map(count(...), $genres));
    $centres = array_map(static fn(array $members): array => array_map(static fn(float ...$values): float => array_sum($values) / count($values), ...$members), $genres);

    $root = lowerRoot(spreadInside($genres, $centres, $total));
    $whiteCentres = array_map(static fn(array $centre): array => solveLower($root, $centre), $centres);
    $shares = array_map(static fn(array $members): float => count($members) / $total, $genres);
    $weights = [];
    foreach (mainDirections($whiteCentres, $shares, SoundMeasure::COUNT) as [$direction, $strength]) {
        $factor = sqrt($strength / ($strength + HALF_WEIGHT_AT));
        $weights[] = array_map(static fn(float $value): float => $value * $factor, solveUpper($root, $direction));
    }
    printf("%d genres teach.\n", count($genres));

    $row = static fn(array $values): string => '[' . implode(', ', array_map(static fn(float $value): string => sprintf('%.5g', $value), $values)) . ']';
    file_put_contents(WEIGHTS_FILE, "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Recommendation\\Domain\\Sound;\n\n"
        . "/** Written by scripts/sound/learn.php; docs/verification/similar-sound.md names the music it learned from. */\n"
        . "final class SoundWeights\n{\n"
        . '    public const array MEANS = ' . $row($means) . ";\n\n"
        . '    public const array DEVIATIONS = ' . $row($deviations) . ";\n\n"
        . "    /** One row per number of the measure, one column per feature. */\n"
        . "    public const array WEIGHTS = [\n" . implode('', array_map(static fn(array $values): string => '        ' . $row($values) . ",\n", $weights)) . "    ];\n}\n");
}

/**
 * The covariance of the features around their genre's centre, as a lower triangle.
 *
 * @param array<int, list<list<float>>> $genres
 * @param array<int, list<float>>       $centres
 *
 * @return list<list<float>>
 */
function spreadInside(array $genres, array $centres, int $total): array
{
    $size = SoundFeatures::COUNT;
    $spread = array_map(static fn(int $row): array => array_fill(0, $row + 1, 0.0), range(0, $size - 1));
    foreach ($genres as $genre => $members) {
        foreach ($members as $member) {
            $offsets = array_map(static fn(float $value, float $centre): float => $value - $centre, $member, $centres[$genre]);
            for ($row = 0; $row < $size; $row++) {
                $value = $offsets[$row];
                for ($column = 0; $column <= $row; $column++) {
                    $spread[$row][$column] += $value * $offsets[$column];
                }
            }
        }
    }
    foreach ($spread as $row => $values) {
        foreach ($values as $column => $value) {
            $spread[$row][$column] = $value / $total * ($row === $column ? 1 : 1 - SHRINKAGE);
        }
    }

    return $spread;
}

/**
 * The Cholesky factor of a symmetric matrix given as a lower triangle.
 *
 * @param list<list<float>> $matrix
 *
 * @return list<list<float>>
 */
function lowerRoot(array $matrix): array
{
    $root = [];
    foreach ($matrix as $row => $values) {
        foreach ($values as $column => $value) {
            for ($index = 0; $index < $column; $index++) {
                $value -= $root[$row][$index] * $root[$column][$index];
            }
            $root[$row][$column] = $row === $column ? sqrt($value) : $value / $root[$column][$column];
        }
    }

    return $root;
}

/**
 * Solves L x = b.
 *
 * @param list<list<float>> $root
 * @param list<float>       $vector
 *
 * @return list<float>
 */
function solveLower(array $root, array $vector): array
{
    $solution = [];
    foreach ($vector as $row => $value) {
        for ($index = 0; $index < $row; $index++) {
            $value -= $root[$row][$index] * $solution[$index];
        }
        $solution[$row] = $value / $root[$row][$row];
    }

    return $solution;
}

/**
 * Solves Lᵀ x = b.
 *
 * @param list<list<float>> $root
 * @param list<float>       $vector
 *
 * @return list<float>
 */
function solveUpper(array $root, array $vector): array
{
    $solution = [];
    for ($row = count($vector) - 1; $row >= 0; $row--) {
        $value = $vector[$row];
        for ($index = $row + 1; $index < count($vector); $index++) {
            $value -= $root[$index][$row] * $solution[$index];
        }
        $solution[$row] = $value / $root[$row][$row];
    }
    ksort($solution);

    return array_values($solution);
}

/**
 * The strongest directions of the weighted spread of the centres, by power iteration.
 *
 * @param array<int, list<float>> $centres
 * @param array<int, float>       $shares
 *
 * @return list<array{list<float>, float}> direction and strength
 */
function mainDirections(array $centres, array $shares, int $count): array
{
    $random = new Randomizer(new Mt19937(3));
    $found = [];
    while (count($found) < $count) {
        $direction = array_map(static fn(): float => $random->getFloat(-1, 1), range(1, SoundFeatures::COUNT));
        $strength = 0.0;
        for ($round = 0; $round < 300; $round++) {
            $next = array_fill(0, SoundFeatures::COUNT, 0.0);
            foreach ($centres as $genre => $centre) {
                $part = dot($centre, $direction) * $shares[$genre];
                $next = array_map(static fn(float $value, float $other): float => $value + $part * $other, $next, $centre);
            }
            foreach ($found as [$stronger]) {
                $part = dot($next, $stronger);
                $next = array_map(static fn(float $value, float $other): float => $value - $part * $other, $next, $stronger);
            }
            $strength = sqrt(dot($next, $next));
            $direction = array_map(static fn(float $value): float => $value / $strength, $next);
        }
        $found[] = [$direction, $strength];
    }

    return $found;
}

/**
 * @param list<float> $a
 * @param list<float> $b
 */
function dot(array $a, array $b): float
{
    return array_sum(array_map(static fn(float $x, float $y): float => $x * $y, $a, $b));
}

/**
 * Asks each clip for its nearest clips by other artists.
 *
 * @param list<array{genre: string, artist: string, sound: list<float>}> $clips
 */
function report(array $clips): void
{
    $same = $right = 0;
    $genres = $rings = $nearest = $last = [];
    foreach ($clips as $clip) {
        $distances = [];
        foreach ($clips as $index => $other) {
            if ($other['artist'] !== $clip['artist']) {
                $steps = array_map(static fn(float $a, float $b): float => $a - $b, $clip['sound'], $other['sound']);
                $distances[$index] = $distance = sqrt(dot($steps, $steps));
                $ring = (int) ($distance * 2);
                $rings[$ring] ??= [0, 0];
                $rings[$ring][0]++;
                $rings[$ring][1] += (int) ($other['genre'] === $clip['genre']);
            }
        }
        asort($distances);
        $near = array_slice($distances, 0, NEIGHBOURS, true);
        [$nearest[], $last[]] = [array_first($near), array_last($near)];
        $votes = array_keys($near)
            |> (static fn(array $places): array => array_map(static fn(int $place): string => $clips[$place]['genre'], $places))
            |> array_count_values(...);
        arsort($votes);
        $agreeing = $votes[$clip['genre']] ?? 0;
        $same += $agreeing;
        $right += (int) (array_key_first($votes) === $clip['genre']);
        $genres[$clip['genre']] ??= [0, 0];
        $genres[$clip['genre']][0] += NEIGHBOURS;
        $genres[$clip['genre']][1] += $agreeing;
    }
    printf("Same genre among the %d nearest: %.1f %%. Majority right: %.1f %%.\n", NEIGHBOURS, 100 * $same / count($clips) / NEIGHBOURS, 100 * $right / count($clips));
    ksort($genres);
    foreach ($genres as $genre => [$asked, $agreeing]) {
        printf("  %-14s %.1f %%\n", $genre, 100 * $agreeing / $asked);
    }
    ksort($rings);
    echo "Distance, pairs, same genre:\n";
    foreach ($rings as $ring => [$pairs, $agreeing]) {
        printf("  %.1f to %.1f  %7d  %.1f %%\n", $ring / 2, ($ring + 1) / 2, $pairs, 100 * $agreeing / $pairs);
    }
    foreach (['nearest' => $nearest, NEIGHBOURS . 'th nearest' => $last] as $label => $values) {
        sort($values);
        printf("The %s clip: %.2f in the middle, %.2f for nine of ten.\n", $label, $values[intdiv(count($values), 2)], $values[(int) (count($values) * 0.9)]);
    }
}
