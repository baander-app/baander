<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine;

use App\Books\Application\Port\BookPositionStoreInterface;
use App\Books\Application\Port\StoredPosition;
use App\Books\Application\Port\StoredPositionsInterface;
use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\Place;
use App\Books\Infrastructure\Doctrine\Entity\BookEntity;
use App\Books\Infrastructure\Doctrine\Entity\BookPositionEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL where DQL has no form: for lock modes other than FOR UPDATE, the upserts and UPDATE … FROM. */
#[AsAlias(BookPositionStoreInterface::class)]
#[AsAlias(StoredPositionsInterface::class)]
final readonly class BookPositionStore implements BookPositionStoreInterface, StoredPositionsInterface
{
    private const string POSITION = 'SELECT p.numbering, p.section, p.charIndex, p.textBefore, p.textAfter, p.share, p.charactersInSight, p.readAt, p.observedAt FROM ' . BookPositionEntity::class . ' p';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * FOR SHARE, because an account deletion holds the account FOR NO KEY UPDATE while it collects the member's
     * positions. FOR KEY SHARE passes that lock: the deletion would hold a position that this transaction waits
     * for, and then wait for the account.
     */
    #[\Override]
    public function holdMember(Uuid $member): bool
    {
        return $this->transaction()->fetchOne('SELECT 1 FROM users WHERE id = :id FOR SHARE', ['id' => $member->toString()]) !== false;
    }

    /** FOR KEY SHARE, the mode of the foreign-key check: it lets imports and corrections change the book. */
    #[\Override]
    public function holdBook(PublicId $book, LibraryReadScope $scope): ?Uuid
    {
        $row = $this->transaction()->fetchAssociative('SELECT id, library_id FROM books WHERE public_id = :book FOR KEY SHARE', ['book' => $book->toString()]);

        return $row === false || !$scope->allows(Uuid::fromString($row['library_id'])) ? null : Uuid::fromString($row['id']);
    }

    #[\Override]
    public function recordPlace(Uuid $member, Uuid $book, Anchor $anchor, int $charactersBefore, int $charactersInSight, DateTimeImmutable $observedAt): void
    {
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO book_positions AS stored (
                    user_id, book_id, numbering, section, char_index, text_before, text_after, share, characters_before, characters_in_sight, observed_at
                )
                VALUES (:member, :book, :numbering, :section, :character, :before, :after, :share, :characters, :sight, :observed)
                ON CONFLICT (user_id, book_id) DO UPDATE
                SET numbering = EXCLUDED.numbering, section = EXCLUDED.section, char_index = EXCLUDED.char_index, text_before = EXCLUDED.text_before,
                    text_after = EXCLUDED.text_after, share = EXCLUDED.share, characters_before = EXCLUDED.characters_before,
                    characters_in_sight = EXCLUDED.characters_in_sight, observed_at = EXCLUDED.observed_at
                WHERE EXCLUDED.observed_at > stored.observed_at
                SQL,
            [
                'member' => $member->toString(),
                'book' => $book->toString(),
                'numbering' => $anchor->numbering,
                'section' => $anchor->place->section,
                'character' => $anchor->place->character,
                'before' => $anchor->before,
                'after' => $anchor->after,
                'share' => $anchor->share,
                'characters' => $charactersBefore,
                'sight' => $charactersInSight,
                'observed' => $observedAt,
            ],
            ['section' => Types::INTEGER, 'character' => Types::INTEGER, 'characters' => Types::INTEGER, 'sight' => Types::INTEGER, 'observed' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function recordRead(Uuid $member, Uuid $book, DateTimeImmutable $observedAt): void
    {
        $this->clearPlace($member, $book, $observedAt, $observedAt);
    }

    #[\Override]
    public function markUnread(Uuid $member, Uuid $book, DateTimeImmutable $at): void
    {
        $this->clearPlace($member, $book, null, $at);
    }

    private function clearPlace(Uuid $member, Uuid $book, ?DateTimeImmutable $readAt, DateTimeImmutable $observedAt): void
    {
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO book_positions AS stored (user_id, book_id, observed_at, read_at)
                VALUES (:member, :book, :observed, :read)
                ON CONFLICT (user_id, book_id) DO UPDATE
                SET numbering = NULL, section = NULL, char_index = NULL, text_before = NULL, text_after = NULL, share = NULL, characters_before = NULL,
                    characters_in_sight = NULL, observed_at = EXCLUDED.observed_at, read_at = EXCLUDED.read_at
                WHERE EXCLUDED.observed_at > stored.observed_at
                SQL,
            ['member' => $member->toString(), 'book' => $book->toString(), 'observed' => $observedAt, 'read' => $readAt],
            ['observed' => Types::DATETIME_IMMUTABLE, 'read' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function find(Uuid $member, Uuid $book): StoredPosition
    {
        return $this->position(self::POSITION . ' WHERE p.userId = :member AND p.bookId = :book', ['member' => $member->toString(), 'book' => $book->toString()])
            ?? new StoredPosition();
    }

    #[\Override]
    public function of(PublicId $book, Uuid $member): ?StoredPosition
    {
        return $this->position(
            self::POSITION . ' JOIN ' . BookEntity::class . ' b WITH b.id = p.bookId WHERE p.userId = :member AND b.publicId = :book',
            ['member' => $member->toString(), 'book' => $book->toString()],
        );
    }

    /**
     * The books come first, as in a report: while they are held FOR UPDATE no position and no mark is added to
     * them. The positions follow in the order of members and books, and an account deletion locks those of its
     * member in the order of books.
     */
    #[\Override]
    public function holdAll(Uuid ...$books): void
    {
        foreach ([
            'SELECT 1 FROM books WHERE id IN (:books) ORDER BY id FOR UPDATE',
            'SELECT 1 FROM book_positions WHERE book_id IN (:books) ORDER BY user_id, book_id FOR UPDATE',
        ] as $locking) {
            $this->transaction()->executeQuery(
                $locking,
                ['books' => array_map(static fn (Uuid $book): string => $book->toString(), $books)],
                ['books' => ArrayParameterType::STRING],
            )->free();
        }
    }

    #[\Override]
    public function join(Uuid $from, Uuid $into): void
    {
        $books = ['from' => $from->toString(), 'into' => $into->toString()];
        $this->transaction()->executeStatement(
            <<<'SQL'
                UPDATE book_positions stored
                SET (numbering, section, char_index, text_before, text_after, share, characters_before, characters_in_sight) = (
                        SELECT later.numbering, later.section, later.char_index, later.text_before, later.text_after, later.share,
                            later.characters_before, later.characters_in_sight
                        FROM book_positions later
                        WHERE later.user_id = stored.user_id AND later.book_id IN (:from, :into)
                        ORDER BY later.observed_at DESC, later.book_id = :into DESC
                        LIMIT 1
                    ),
                    observed_at = GREATEST(stored.observed_at, joined.observed_at),
                    read_at = GREATEST(stored.read_at, joined.read_at)
                FROM book_positions joined
                WHERE stored.book_id = :into AND joined.book_id = :from AND joined.user_id = stored.user_id
                SQL,
            $books,
        );
        $positions = BookPositionEntity::class;
        $this->entityManager
            ->createQuery("DELETE FROM {$positions} p WHERE p.bookId = :from AND p.userId IN (SELECT kept.userId FROM {$positions} kept WHERE kept.bookId = :into)")
            ->execute($books);
        $this->entityManager
            ->createQuery("UPDATE {$positions} p SET p.bookId = :into WHERE p.bookId = :from")
            ->execute($books);
    }

    /** @param array<string, string> $parameters */
    private function position(string $query, array $parameters): ?StoredPosition
    {
        $row = $this->entityManager->createQuery($query)->execute($parameters)[0] ?? null;

        return $row === null ? null : new StoredPosition(
            $row['numbering'] === null ? null : new Anchor(new Place($row['section'], $row['charIndex']), $row['numbering'], $row['textBefore'], $row['textAfter'], $row['share']),
            $row['readAt'],
            $row['observedAt'],
            $row['charactersInSight'] ?? 0,
        );
    }

    private function transaction(): Connection
    {
        $connection = $this->entityManager->getConnection();

        return $connection->isTransactionActive()
            ? $connection
            : throw new LogicException('Places are written inside the transaction that holds their member and book.');
    }
}
