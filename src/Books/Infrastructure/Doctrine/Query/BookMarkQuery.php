<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Query;

use App\Books\Application\Port\BookMarkReadInterface;
use App\Books\Domain\Model\BookMark;
use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\Highlight;
use App\Books\Domain\ValueObject\Place;
use App\Books\Infrastructure\Doctrine\Entity\BookEntity;
use App\Books\Infrastructure\Doctrine\Entity\BookMarkEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MarkColor;
use App\Shared\Infrastructure\Doctrine\MarkWords;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(BookMarkReadInterface::class)]
final readonly class BookMarkQuery implements BookMarkReadInterface
{
    /** What mark() reads of the entity `m`. */
    public const string COLUMNS = 'm.publicId, m.numbering, m.section, m.charIndex, m.textBefore, m.textAfter, m.share, m.note, m.passage, m.text, m.color, m.createdAt, m.updatedAt';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function inBook(PublicId $book, Uuid $member): array
    {
        $rows = $this->entityManager->createQuery(
            'SELECT ' . self::COLUMNS . ' FROM ' . BookMarkEntity::class . ' m JOIN ' . BookEntity::class . ' b WITH b.id = m.bookId'
            . ' WHERE b.publicId = :book AND m.userId = :member ORDER BY m.createdAt, m.id',
        )->execute(['book' => $book->toString(), 'member' => $member->toString()]);

        return array_map(self::mark(...), $rows);
    }

    /**
     * @param array{
     *     publicId: string, numbering: string, section: int, charIndex: int, textBefore: string, textAfter: string, share: ?float,
     *     note: ?string, passage: ?string, text: ?string, color: ?string, createdAt: DateTimeImmutable, updatedAt: DateTimeImmutable,
     * } $row
     */
    public static function mark(array $row): BookMark
    {
        return new BookMark(
            PublicId::fromString($row['publicId']),
            new Anchor(new Place($row['section'], $row['charIndex']), $row['numbering'], $row['textBefore'], $row['textAfter'], $row['share']),
            $row['note'],
            $row['color'] === null ? null : new Highlight((string) $row['passage'], (string) $row['text'], MarkColor::from($row['color'])),
            $row['createdAt'],
            $row['updatedAt'],
        );
    }

    /** SQL because DQL has neither ILIKE nor ALL over a list of patterns. */
    #[\Override]
    public function everywhere(Uuid $member, SearchOptions $options, LibraryReadScope $scope): array
    {
        [$noted, $words] = MarkWords::condition($options->getQuery(), 'mark.note', 'mark.text');
        [$allowed, $present] = [BookCatalogQuery::inScope($scope), BookCatalogQuery::PRESENT];
        $from = <<<SQL
            FROM book_marks mark
            JOIN books book ON book.id = mark.book_id
            WHERE mark.user_id = :member AND {$noted} AND {$allowed} AND {$present}
            SQL;
        $parameters = ['member' => $member->toString(), 'words' => $words, 'libraries' => $scope->getLibraryIds()];
        $types = ['words' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING];
        $connection = $this->entityManager->getConnection();
        $rows = $connection->fetchAllAssociative(
            'SELECT book.public_id AS book, mark.public_id, mark.numbering, mark.section, mark.char_index, mark.text_before, mark.text_after, mark.share, mark.note,'
            . " mark.passage, mark.text, mark.color, mark.created_at, mark.updated_at {$from}"
            . ' ORDER BY mark.updated_at DESC, mark.id DESC LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
            $types,
        );

        return [
            'total' => $connection->fetchOne("SELECT count(*) {$from}", $parameters, $types),
            'marks' => array_map(static fn (array $row): array => [
                'book' => $row['book'],
                'mark' => self::mark([
                    'publicId' => $row['public_id'],
                    'numbering' => $row['numbering'],
                    'section' => $row['section'],
                    'charIndex' => $row['char_index'],
                    'textBefore' => $row['text_before'],
                    'textAfter' => $row['text_after'],
                    'share' => $row['share'],
                    'note' => $row['note'],
                    'passage' => $row['passage'],
                    'text' => $row['text'],
                    'color' => $row['color'],
                    'createdAt' => new DateTimeImmutable($row['created_at']),
                    'updatedAt' => new DateTimeImmutable($row['updated_at']),
                ]),
            ], $rows),
        ];
    }
}
