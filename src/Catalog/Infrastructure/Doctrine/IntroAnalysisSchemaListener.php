<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/** Doctrine cannot nest a composite identifier association inside another identifier. */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class IntroAnalysisSchemaListener
{
    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        if (!$schema->hasTable('catalog_intro_windows')) {
            return;
        }
        $schema->getTable('catalog_intro_windows')->addForeignKeyConstraint(
            'catalog_intro_runs',
            ['library_id', 'season_id'],
            ['library_id', 'season_id'],
            ['onDelete' => 'CASCADE'],
            'fk_catalog_intro_windows_library_id_season_id',
        );
    }
}
