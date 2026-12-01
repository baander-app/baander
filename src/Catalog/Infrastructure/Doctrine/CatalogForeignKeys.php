<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

final class CatalogForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_personal_movie_collections_user_id', 'personal_movie_collections', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_personal_movie_collection_items_collection_id', 'personal_movie_collection_items', 'collection_id', 'personal_movie_collections', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_personal_movie_collection_items_movie_id', 'personal_movie_collection_items', 'movie_id', 'movies', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_catalog_intro_runs_library_id', 'catalog_intro_runs', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_catalog_intro_decisions_link_id', 'catalog_intro_decisions', 'link_id', 'video_placement_episode', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_library_provider_orders_library_id', 'library_provider_orders', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_video_disc_titles_disc_backup_id', 'video_disc_titles', 'disc_backup_id', 'library_disc_backups', 'id', 'CASCADE');
    }
}
