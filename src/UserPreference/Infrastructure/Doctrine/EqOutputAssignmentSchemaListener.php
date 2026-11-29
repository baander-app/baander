<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class EqOutputAssignmentSchemaListener
{
    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        foreach (['devices', 'eq_device_profiles'] as $name) {
            if ($schema->hasTable($name)) {
                $schema->getTable($name)->addUniqueIndex(['public_id', 'user_id'], 'uniq_'.$name.'_public_id_user_id');
            }
        }
        if (!$schema->hasTable('eq_output_assignments')) {
            return;
        }
        $table = $schema->getTable('eq_output_assignments');
        $table->addForeignKeyConstraint('devices', ['device_public_id', 'user_id'], ['public_id', 'user_id'], ['onDelete' => 'CASCADE'], 'fk_eq_output_assignments_device_public_id_user_id');
        $table->addForeignKeyConstraint('eq_device_profiles', ['profile_public_id', 'user_id'], ['public_id', 'user_id'], ['onDelete' => 'CASCADE'], 'fk_eq_output_assignments_profile_public_id_user_id');
    }
}
