<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/** Composite analysis identities and the read-only decision link are mapped as scalar values. */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class OutroAnalysisSchemaListener
{
    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        if (!$schema->hasTable('catalog_outro_runs')) {
            return;
        }
        $schema->getTable('catalog_outro_runs')->addForeignKeyConstraint(
            'libraries', ['library_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_catalog_outro_runs_library_id',
        );
        if ($schema->hasTable('catalog_outro_windows')) {
            $schema->getTable('catalog_outro_windows')->addForeignKeyConstraint(
                'catalog_outro_runs', ['library_id', 'season_id'], ['library_id', 'season_id'],
                ['onDelete' => 'CASCADE'], 'fk_catalog_outro_windows_library_id_season_id',
            );
        }
        if ($schema->hasTable('catalog_outro_decisions')) {
            $decisions = $schema->getTable('catalog_outro_decisions');
            $decisions->addForeignKeyConstraint(
                'video_placement_episode', ['link_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_catalog_outro_decisions_link_id',
            );
            $decisions->addForeignKeyConstraint(
                'catalog_outro_runs', ['library_id', 'season_id'], ['library_id', 'season_id'],
                ['onDelete' => 'CASCADE'], 'fk_catalog_outro_decisions_library_id_season_id',
            );
        }
    }
}
