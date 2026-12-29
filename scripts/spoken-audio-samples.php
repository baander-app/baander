<?php

declare(strict_types=1);

/**
 * Downloads the real audiobooks and podcast episodes that a scan is tried with, as far as they are missing:
 *
 *   php scripts/spoken-audio-samples.php <folder outside the repository>
 *
 * When a source has changed its file, put the new one or another recording on the list in `SpokenAudioSamples`.
 */

use Baander\DevQualification\Fixtures\Media\SpokenAudioSamples;

require __DIR__ . '/bootstrap.php';

$folder = $argv[1] ?? '';
if ($folder === '') {
    fwrite(STDERR, "Usage: php scripts/spoken-audio-samples.php <folder outside the repository>\n");
    exit(2);
}
$failed = 0;
foreach (SpokenAudioSamples::files() as $path => $sample) {
    $problem = SpokenAudioSamples::fetch($sample, $folder . '/' . $path);
    $failed += $problem === null ? 0 : 1;
    echo $path, ': ', $problem ?? 'there', "\n";
}
exit($failed === 0 ? 0 : 1);
