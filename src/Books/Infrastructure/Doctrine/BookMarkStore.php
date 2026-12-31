<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine;

use App\Books\Application\Port\BookMarkStoreInterface;
use App\Books\Domain\Model\BookMark;
use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\Highlight;
use App\Books\Infrastructure\Doctrine\Entity\BookEntity;
use App\Books\Infrastructure\Doctrine\Entity\BookMarkEntity;
use App\Books\Infrastructure\Doctrine\Query\BookMarkQuery;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use App\Shared\Domain\ValueObject\MarkColor;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL where DQL has no form: for the order of row locks, the upsert, IS DISTINCT FROM and UPDATE … FROM. */
#[AsAlias(BookMarkStoreInterface::class)]
final readonly class BookMarkStore implements BookMarkStoreInterface
{
    private const string MARK = ' FROM ' . BookMarkEntity::class . ' m WHERE m.userId = :member AND m.publicId = :mark';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function inBook(Uuid $member, Uuid $book): array
    {
        $rows = $this->entityManager
            ->createQuery('SELECT ' . BookMarkQuery::COLUMNS . ' FROM ' . BookMarkEntity::class . ' m WHERE m.userId = :member AND m.bookId = :book ORDER BY m.createdAt, m.id')
            ->execute(['member' => $member->toString(), 'book' => $book->toString()]);

        return array_map(BookMarkQuery::mark(...), $rows);
    }

    /** The unique key makes two devices that set one bookmark wait for each other instead of adding two. */
    #[\Override]
    public function addBookmark(Uuid $member, Uuid $book, Anchor $anchor, string $note, DateTimeImmutable $at): BookMark
    {
        $place = [
            'member' => $member->toString(),
            'book' => $book->toString(),
            'numbering' => $anchor->numbering,
            'section' => $anchor->place->section,
            'character' => $anchor->place->character,
        ];
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO book_marks (id, public_id, user_id, book_id, numbering, section, char_index, text_before, text_after, share, note, created_at, updated_at)
                VALUES (:id, :public_id, :member, :book, :numbering, :section, :character, :before, :after, :share, :note, :at, :at)
                ON CONFLICT (user_id, book_id, numbering, section, char_index) WHERE color IS NULL DO NOTHING
                SQL,
            [
                'id' => Uuid::v7()->toString(),
                'public_id' => new PublicId()->toString(),
                ...$place,
                'before' => $anchor->before,
                'after' => $anchor->after,
                'share' => $anchor->share,
                'note' => MarkText::plain($note),
                'at' => $at,
            ],
            ['section' => Types::INTEGER, 'character' => Types::INTEGER, 'at' => Types::DATETIME_IMMUTABLE],
        );

        return $this->entityManager
            ->createQuery('SELECT ' . BookMarkQuery::COLUMNS . ' FROM ' . BookMarkEntity::class . ' m WHERE m.userId = :member AND m.bookId = :book'
                . ' AND m.numbering = :numbering AND m.section = :section AND m.charIndex = :character AND m.color IS NULL')
            ->execute($place)[0]
            |> BookMarkQuery::mark(...);
    }

    #[\Override]
    public function addHighlight(Uuid $member, Uuid $book, Anchor $anchor, Highlight $highlight, string $note, DateTimeImmutable $at): BookMark
    {
        $mark = new BookMark(new PublicId(), $anchor, MarkText::plain($note), $highlight, $at, $at);
        $this->transaction();
        $this->entityManager->persist(new BookMarkEntity(
            id: Uuid::v7(),
            publicId: $mark->publicId->toString(),
            userId: $member,
            bookId: $book,
            numbering: $anchor->numbering,
            section: $anchor->place->section,
            charIndex: $anchor->place->character,
            textBefore: $anchor->before,
            textAfter: $anchor->after,
            share: $anchor->share,
            note: $mark->note,
            passage: $highlight->passage,
            text: $highlight->text,
            color: $highlight->color->value,
            createdAt: $at,
            updatedAt: $at,
        ));
        $this->entityManager->flush();

        return $mark;
    }

    #[\Override]
    public function bookOf(Uuid $member, PublicId $mark): ?PublicId
    {
        $book = $this->entityManager
            ->createQuery('SELECT b.publicId FROM ' . BookEntity::class . ' b WHERE b.id IN (SELECT m.bookId' . self::MARK . ')')
            ->execute(self::markOf($member, $mark))[0]['publicId'] ?? null;

        return $book === null ? null : PublicId::fromString($book);
    }

    #[\Override]
    public function find(Uuid $member, PublicId $mark): ?BookMark
    {
        $row = $this->entityManager
            ->createQuery('SELECT ' . BookMarkQuery::COLUMNS . self::MARK)
            ->execute(self::markOf($member, $mark))[0] ?? null;

        return $row === null ? null : BookMarkQuery::mark($row);
    }

    #[\Override]
    public function change(Uuid $member, PublicId $mark, ?string $note, ?MarkColor $color, DateTimeImmutable $at): ?BookMark
    {
        // Only what is given is set, so that two devices can change the note and the color at once.
        $this->transaction()->executeStatement(
            <<<'SQL'
                UPDATE book_marks
                SET note = CASE WHEN :keeps_note THEN note ELSE :note END, color = COALESCE(:color, color), updated_at = :at
                WHERE user_id = :member AND public_id = :mark
                    AND ((NOT :keeps_note AND note IS DISTINCT FROM :note) OR color <> :color)
                SQL,
            [
                ...self::markOf($member, $mark),
                'keeps_note' => $note === null,
                'note' => MarkText::plain((string) $note),
                'color' => $color?->value,
                'at' => $at,
            ],
            ['keeps_note' => Types::BOOLEAN, 'at' => Types::DATETIME_IMMUTABLE],
        );

        return $this->find($member, $mark);
    }

    #[\Override]
    public function remove(Uuid $member, PublicId $mark): void
    {
        $this->transaction();
        $this->entityManager->createQuery('DELETE' . self::MARK)->execute(self::markOf($member, $mark));
    }

    /** By member, book and mark: an account deletion locks those of its member in the order of books and marks. */
    #[\Override]
    public function holdAll(Uuid ...$books): void
    {
        $this->transaction()->executeQuery(
            'SELECT 1 FROM book_marks WHERE book_id IN (:books) ORDER BY user_id, book_id, id FOR UPDATE',
            ['books' => array_map(static fn (Uuid $book): string => $book->toString(), $books)],
            ['books' => ArrayParameterType::STRING],
        )->free();
    }

    /** Bookmarks of two texts keep their own numbers, and those at one place are found when the place is asked for. */
    #[\Override]
    public function join(Uuid $from, Uuid $into): void
    {
        $books = ['from' => $from->toString(), 'into' => $into->toString()];
        // The time of the change is that of the note, since nothing else about a bookmark changes.
        $this->transaction()->executeStatement(
            <<<'SQL'
                UPDATE book_marks stored
                SET note = CASE
                        WHEN joined.note IS NULL OR joined.note = stored.note THEN stored.note
                        WHEN joined.updated_at < stored.updated_at THEN concat_ws(E'\n\n', joined.note, stored.note)
                        ELSE concat_ws(E'\n\n', stored.note, joined.note)
                    END,
                    created_at = LEAST(stored.created_at, joined.created_at),
                    updated_at = GREATEST(stored.updated_at, joined.updated_at)
                FROM book_marks joined
                WHERE stored.book_id = :into AND joined.book_id = :from AND joined.user_id = stored.user_id
                    AND joined.numbering = stored.numbering AND joined.section = stored.section AND joined.char_index = stored.char_index
                    AND stored.color IS NULL AND joined.color IS NULL
                SQL,
            $books,
        );
        $marks = BookMarkEntity::class;
        $this->entityManager
            ->createQuery("DELETE FROM {$marks} m WHERE m.bookId = :from AND m.color IS NULL AND EXISTS (SELECT 1 FROM {$marks} kept WHERE kept.bookId = :into"
                . ' AND kept.userId = m.userId AND kept.numbering = m.numbering AND kept.section = m.section AND kept.charIndex = m.charIndex AND kept.color IS NULL)')
            ->execute($books);
        $this->entityManager
            ->createQuery("UPDATE {$marks} m SET m.bookId = :into WHERE m.bookId = :from")
            ->execute($books);
    }

    /** @return array{member: string, mark: string} */
    private static function markOf(Uuid $member, PublicId $mark): array
    {
        return ['member' => $member->toString(), 'mark' => $mark->toString()];
    }

    private function transaction(): Connection
    {
        $connection = $this->entityManager->getConnection();

        return $connection->isTransactionActive()
            ? $connection
            : throw new LogicException('Marks are written inside the transaction that holds their member and book.');
    }
}
