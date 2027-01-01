<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/** The foreign keys of the audiobook and podcast tables, whose columns their mappings hold as scalars. */
final class SpokenAudioForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    #[\Override]
    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_audiobooks_library_id', 'audiobooks', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_audiobooks_cover_image_id', 'audiobooks', 'cover_image_id', 'images', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_audiobook_files_book_id', 'audiobook_files', 'book_id', 'audiobooks', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_audiobook_files_library_id', 'audiobook_files', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_audiobook_chapters_file_id', 'audiobook_chapters', 'file_id', 'audiobook_files', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_listening_positions_user_id', 'listening_positions', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_listening_positions_audiobook_id', 'listening_positions', 'audiobook_id', 'audiobooks', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_listening_positions_podcast_episode_id', 'listening_positions', 'podcast_episode_id', 'podcast_episodes', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_shows_library_id', 'podcast_shows', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_shows_cover_image_id', 'podcast_shows', 'cover_image_id', 'images', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_podcast_episodes_show_id', 'podcast_episodes', 'show_id', 'podcast_shows', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_episodes_library_id', 'podcast_episodes', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_episodes_cover_image_id', 'podcast_episodes', 'cover_image_id', 'images', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_podcast_chapters_episode_id', 'podcast_chapters', 'episode_id', 'podcast_episodes', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_feeds_show_id', 'podcast_feeds', 'show_id', 'podcast_shows', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_feeds_library_id', 'podcast_feeds', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_feeds_added_by', 'podcast_feeds', 'added_by', 'users', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_podcast_enclosures_episode_id', 'podcast_enclosures', 'episode_id', 'podcast_episodes', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_enclosures_show_id', 'podcast_enclosures', 'show_id', 'podcast_shows', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_awaited_subscriptions_user_id', 'podcast_awaited_subscriptions', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_awaited_subscriptions_library_id', 'podcast_awaited_subscriptions', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_show_choices_user_id', 'podcast_show_choices', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_podcast_show_choices_show_id', 'podcast_show_choices', 'show_id', 'podcast_shows', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_listening_positions_audiobook_file_id', 'listening_positions', 'audiobook_file_id', 'audiobook_files', 'id', 'SET NULL');
    }
}
