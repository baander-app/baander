<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * The download tables' keys into other contexts' tables, which their mappings hold as scalars. A
 * download and a preset name their device by its public ID and owner, a composite key that a
 * ForeignKeyDeclaration cannot describe, so the schema listener declares those two.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class DownloadForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    private const array DEVICE_KEYS = [
        'offline_downloads' => 'fk_offline_downloads_device_public_id_user_id',
        'download_presets' => 'fk_download_presets_device_public_id_user_id',
    ];

    public function foreignKeys(): iterable
    {
        foreach (['offline_downloads', 'download_estimates', 'download_presets'] as $table) {
            yield new ForeignKeyDeclaration('fk_' . $table . '_user_id', $table, 'user_id', 'users', 'id', 'CASCADE');
        }
        // A prepared file outlives its source, so its owner can still fetch it.
        yield new ForeignKeyDeclaration('fk_offline_downloads_video_id', 'offline_downloads', 'video_id', 'videos', 'id', 'SET NULL');
        // An estimate measures its source; without it, the estimate answers nothing.
        yield new ForeignKeyDeclaration('fk_download_estimates_video_id', 'download_estimates', 'video_id', 'videos', 'id', 'CASCADE');
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        foreach (self::DEVICE_KEYS as $table => $name) {
            if ($schema->hasTable($table)) {
                $schema->getTable($table)->addForeignKeyConstraint('devices', ['device_public_id', 'user_id'], ['public_id', 'user_id'], ['onDelete' => 'CASCADE'], $name);
            }
        }
    }
}
