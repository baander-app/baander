<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Exception\BookChangedException;
use App\Books\Application\Exception\BookNotReadableException;
use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Port\BookFileResolverInterface;
use App\Books\Application\Port\BookMarkStoreInterface;
use App\Books\Application\Port\BookPositionStoreInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Domain\ValueObject\BookCondition;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Runs a member's write about a book in one transaction that locks the account and then the book. */
final readonly class MemberBookWrite
{
    public function __construct(
        private BookPositionStoreInterface $positions,
        private BookMarkStoreInterface $marks,
        private BookFileResolverInterface $files,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(Uuid, ResolvedBookFile): T $write takes the book's ID and the file that members read
     *
     * @return T
     *
     * @throws NotFoundException when the account is gone or the member cannot open the book
     */
    public function of(Uuid $member, PublicId $book, LibraryReadScope $scope, callable $write): mixed
    {
        return $this->transaction->run(function () use ($member, $book, $scope, $write): mixed {
            $this->holdMember($member);
            $id = $this->positions->holdBook($book, $scope);
            $file = $this->files->best($book, $scope);
            if ($id === null || $file === null) {
                throw BooksNotFoundException::book($book);
            }

            return $write($id, $file);
        });
    }

    /**
     * The same for a write that names a place. A book that cannot be opened has none, and is refused with its state.
     *
     * @param ?string $revision of the text in which the client counted the place; null when it did not say
     *
     * @template T
     *
     * @param callable(Uuid, ResolvedBookFile): T $write
     *
     * @return T
     *
     * @throws NotFoundException
     */
    public function atPlace(Uuid $member, PublicId $book, LibraryReadScope $scope, ?string $revision, callable $write): mixed
    {
        return $this->of($member, $book, $scope, static fn (Uuid $id, ResolvedBookFile $file): mixed => match (true) {
            $file->condition !== BookCondition::Readable => throw new BookNotReadableException($file->condition),
            $revision !== null && $revision !== $file->revision() => throw new BookChangedException(),
            default => $write($id, $file),
        });
    }

    /**
     * The same for a mark, whose book is held. A join that this waited for moved the mark on and removed the
     * book, so the mark says again where it is.
     *
     * @template T
     *
     * @param callable(ResolvedBookFile): T $write
     *
     * @return T|null null without a write when the member has no such mark
     *
     * @throws NotFoundException when the account is gone or the member cannot open the book of the mark
     */
    public function ofMark(Uuid $member, PublicId $mark, LibraryReadScope $scope, callable $write): mixed
    {
        return $this->transaction->run(function () use ($member, $mark, $scope, $write): mixed {
            $this->holdMember($member);
            $book = $this->marks->bookOf($member, $mark);
            while ($book !== null && $this->positions->holdBook($book, $scope) === null) {
                $left = $book;
                $book = $this->marks->bookOf($member, $mark);
                if ($book?->equals($left) === true) {
                    throw BooksNotFoundException::book($book);
                }
            }

            return $book === null ? null : $write($this->files->best($book, $scope) ?? throw BooksNotFoundException::book($book));
        });
    }

    private function holdMember(Uuid $member): void
    {
        if (!$this->positions->holdMember($member)) {
            throw new NotFoundException('The member no longer exists.');
        }
    }
}
