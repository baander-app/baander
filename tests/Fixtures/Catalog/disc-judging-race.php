<?php

declare(strict_types=1);

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\DiscJudgingRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $backup] = $_SERVER['argv'];
$connection = ArtistImportIdentityRace::connect($schema, $application);
$connection->executeStatement("SET lock_timeout = '15s'");
$manager = ArtistImportIdentityRace::entityManager($connection);
$connection->transactional(static function () use ($manager, $backup): void {
    DiscJudgingRace::ingest($manager, Uuid::fromString($backup));
});
