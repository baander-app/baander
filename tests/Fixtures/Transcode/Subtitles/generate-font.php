#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\DevQualification\Fixtures\Media\CommandLine;
use Baander\DevQualification\Fixtures\Media\QualificationFont;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

const FONT_USAGE = 'Usage: php tests/Fixtures/Transcode/Subtitles/generate-font.php [OUTPUT]' . "\n"
    . 'Regenerates the original qualification font, by default over qualification.ttf beside this script.' . "\n";

try {
    $options = CommandLine::parse(array_slice($_SERVER['argv'], 1), ['output?']);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . FONT_USAGE);
    exit(2);
}
$output = (string) ($options['output'] ?? __DIR__ . '/qualification.ttf');
$contents = QualificationFont::definition()->compile();
if (file_put_contents($output, $contents) !== strlen($contents)) {
    fwrite(STDERR, 'Cannot write ' . $output . ".\n");
    exit(1);
}
