<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Reading\Application\DTO\TitleToRead;
use App\Reading\Application\Port\PublicationLanguageStoreInterface;
use App\Reading\Infrastructure\Doctrine\Entity\PublicationEntity;
use App\Reading\Infrastructure\Doctrine\Query\ReadingCatalogQuery;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final readonly class PublicationLanguageStore implements PublicationLanguageStoreInterface
{
    /** The magazines of the title `publication` with the files that have words. */
    private const string WITH_WORDS = <<<'SQL'
        FROM publication_issues issue
        JOIN issue_copies copy ON copy.issue_id = issue.id
        WHERE issue.publication_id = publication.id AND issue.kind = 'magazine'
            AND EXISTS (SELECT 1 FROM issue_page_texts text WHERE text.copy_id = copy.id)
        SQL;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * SQL because DQL has no lateral join. An issue counts with its file, since one that moves to another title brings
     * words there without a change of the file.
     */
    #[\Override]
    public function next(): ?TitleToRead
    {
        $withWords = self::WITH_WORDS;
        $row = $this->entityManager->getConnection()->fetchAssociative(
            <<<SQL
                SELECT publication.id, changed.at
                FROM publications publication
                CROSS JOIN LATERAL (SELECT max(GREATEST(copy.updated_at, issue.updated_at)) AS at {$withWords}) changed
                WHERE publication.language IS NULL AND NOT publication.language_locked
                    AND changed.at > COALESCE(publication.language_read_at, '-infinity')
                ORDER BY publication.id
                LIMIT 1
                SQL,
        );

        return $row === false ? null : new TitleToRead(Uuid::fromString($row['id']), new DateTimeImmutable($row['at']));
    }

    /** SQL because DQL numbers no rows. Choosing the files first keeps the texts of a daily newspaper out of the sort. */
    #[\Override]
    public function pages(Uuid $publication, int $limit): array
    {
        [$withWords, $newestFirst] = [self::WITH_WORDS, ReadingCatalogQuery::NEWEST_FIRST];

        /** @var list<string> */
        return $this->entityManager->getConnection()->fetchFirstColumn(
            <<<SQL
                SELECT page.text
                FROM publications publication
                CROSS JOIN LATERAL (
                    SELECT copy.id, row_number() OVER (ORDER BY {$newestFirst}, copy.id) AS place
                    {$withWords}
                    ORDER BY place
                    LIMIT :limit
                ) newest
                JOIN issue_page_texts page ON page.copy_id = newest.id
                WHERE publication.id = :publication
                ORDER BY newest.place, page.page
                LIMIT :limit
                SQL,
            ['publication' => $publication->toString(), 'limit' => $limit],
        );
    }

    /**
     * SQL because DQL has no SKIP LOCKED. Under the lock of the row the condition is checked on its newest version, so
     * a language that was set meanwhile stays.
     */
    #[\Override]
    public function keep(TitleToRead $title, ?string $language): bool
    {
        return $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                UPDATE publications SET language = :language, language_read_at = :changed, updated_at = clock_timestamp()
                WHERE id = (SELECT id FROM publications WHERE id = :id AND NOT language_locked FOR NO KEY UPDATE SKIP LOCKED)
                SQL,
            ['language' => $language, 'changed' => $title->changedAt, 'id' => $title->id->toString()],
            ['changed' => Types::DATETIME_IMMUTABLE],
        ) === 1;
    }

    #[\Override]
    public function set(Uuid $publication, ?string $language): void
    {
        $this->entityManager->createQuery(
            'UPDATE ' . PublicationEntity::class . ' p SET p.language = :language, p.languageLocked = :locked, p.languageReadAt = NULL, p.updatedAt = :updated WHERE p.id = :id',
        )
            ->setParameter('language', $language)
            ->setParameter('locked', $language !== null, Types::BOOLEAN)
            ->setParameter('updated', new DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $publication->toString())
            ->execute();
    }
}
