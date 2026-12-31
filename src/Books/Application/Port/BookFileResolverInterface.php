<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface BookFileResolverInterface
{
    /**
     * The best of the book's files that are there: a readable one before the others, then the oldest. Null when
     * no file is there, when the book lies outside the scope, and when it does not exist.
     */
    public function best(PublicId $book, LibraryReadScope $scope): ?ResolvedBookFile;

    /**
     * @param list<string> $books public IDs of books in the scope of the caller
     *
     * @return array<string, ResolvedBookFile> by the public ID, without the books that have no file
     */
    public function bestOf(array $books): array;
}
