<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/** The foreign keys of the audiobook tables, whose columns their mappings hold as scalars. */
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
        yield new ForeignKeyDeclaration('fk_listening_positions_audiobook_file_id', 'listening_positions', 'audiobook_file_id', 'audiobook_files', 'id', 'SET NULL');
    }
}
