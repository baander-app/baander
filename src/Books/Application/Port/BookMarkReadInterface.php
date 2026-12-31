<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Books\Domain\Model\BookMark;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface BookMarkReadInterface
{
    /** @return list<BookMark> the oldest first */
    public function inBook(PublicId $book, Uuid $member): array;

    /**
     * The last changed first, from the books in the scope whose file is there. The query's words, and what stands
     * in quotation marks, all have to be in the note or the passage, in any order and case.
     *
     * @return array{total: int, marks: list<array{book: string, mark: BookMark}>} the book by its public ID
     */
    public function everywhere(Uuid $member, SearchOptions $options, LibraryReadScope $scope): array;
}
