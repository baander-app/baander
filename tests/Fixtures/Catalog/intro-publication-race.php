<?php

declare(strict_types=1);

use App\Catalog\Infrastructure\Doctrine\DbalIntroAnalysisRuns;
use App\Catalog\Infrastructure\Doctrine\Repository\IntroDecisionStore;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\LibraryFileAvailability;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$connection = ArtistImportIdentityRace::connect($argv[1], $argv[1] . '_publication');
$manager = ArtistImportIdentityRace::entityManager($connection);
$decisions = new IntroDecisionStore($manager, new LibraryFileAvailability(new LibraryFileIndexRepository($manager)));
$runs = new DbalIntroAnalysisRuns($connection, $decisions);
$claim = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
$link = $argv[3];
echo "ready\n";
$finished = $runs->finish($claim, ['version' => 'race', 'hashes' => [$link => 'original']], true, [
    $link => ['source' => 'fingerprint', 'startMs' => 10000, 'endMs' => 60000],
]);
echo json_encode(['finished' => $finished], JSON_THROW_ON_ERROR) . "\n";
