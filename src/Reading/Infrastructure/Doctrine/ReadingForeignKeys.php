<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/** The reading tables' foreign keys, whose columns their mappings hold as scalars. */
final class ReadingForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_publications_library_id', 'publications', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_publication_issues_library_id', 'publication_issues', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_publication_issues_publication_id', 'publication_issues', 'publication_id', 'publications', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_issue_copies_issue_id', 'issue_copies', 'issue_id', 'publication_issues', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_issue_copies_library_id', 'issue_copies', 'library_id', 'libraries', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_issue_copies_cover_image_id', 'issue_copies', 'cover_image_id', 'images', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_issue_page_texts_copy_id', 'issue_page_texts', 'copy_id', 'issue_copies', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_issue_copy_recognitions_copy_id', 'issue_copy_recognitions', 'copy_id', 'issue_copies', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_reading_positions_user_id', 'reading_positions', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_reading_positions_issue_id', 'reading_positions', 'issue_id', 'publication_issues', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_page_marks_user_id', 'page_marks', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_page_marks_issue_id', 'page_marks', 'issue_id', 'publication_issues', 'id', 'CASCADE');
    }
}
