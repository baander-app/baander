<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/** The foreign keys of the tables of books, whose columns their mappings hold as scalars. */
final class BooksForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    #[\Override]
    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_books_library_id', 'books', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_files_book_id', 'book_files', 'book_id', 'books', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_files_library_id', 'book_files', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_files_cover_image_id', 'book_files', 'cover_image_id', 'images', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_book_section_texts_file_id', 'book_section_texts', 'file_id', 'book_files', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_passages_file_id', 'book_passages', 'file_id', 'book_files', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_positions_user_id', 'book_positions', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_positions_book_id', 'book_positions', 'book_id', 'books', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_marks_user_id', 'book_marks', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_marks_book_id', 'book_marks', 'book_id', 'books', 'id', 'CASCADE');
    }
}
