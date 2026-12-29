<?php

declare(strict_types=1);

use Baander\MediaMetadata\Tests\Support\SpokenAudioFiles;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

/**
 * Makes the files of this folder again: php packages/baander-media-metadata/tests/Fixtures/spoken-audio/generate.php
 */
new SpokenAudioFiles(__DIR__)->write();
