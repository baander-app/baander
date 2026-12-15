<?php

declare(strict_types=1);

namespace Baander\DevQualification\Acceptance;

use Baander\Containers\Docker\Client;
use Baander\DevEnvironment\Runtime\Database;

/** A Database that, on the rehearsal's catalog query, proves the restored PGroonga index and identity sequence. */
final class VerifiedDrillDatabase extends Database
{
    public bool $restoredProbe = false;
    public Client $drillDocker;

    public function sql(array $instance, string $sql, ?string $container = null): array
    {
        $result = parent::sql($instance, $sql, $container);
        if ($container !== null && str_starts_with($container, 'baander-rehearsal-') && $sql === self::CATALOG_SQL) {
            DatabaseDrill::check(DatabaseDrill::sql($this->drillDocker, $container, "SELECT id FROM development_checkpoint_probe WHERE value &@~ 'library'") === '1');
            DatabaseDrill::check(DatabaseDrill::sql($this->drillDocker, $container, "INSERT INTO development_checkpoint_probe(value) VALUES ('next') RETURNING id") === '2');
            $this->restoredProbe = true;
        }
        return $result;
    }
}
