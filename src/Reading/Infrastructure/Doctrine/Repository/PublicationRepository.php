<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Repository;

use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Model\IssueCopyState;
use App\Reading\Domain\Model\IssueState;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\Model\PublicationState;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\CoverFingerprint;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueKind;
use App\Reading\Domain\ValueObject\StatedIssue;
use App\Reading\Infrastructure\Doctrine\Entity\IssueCopyEntity;
use App\Reading\Infrastructure\Doctrine\Entity\IssueCopyRecognitionEntity;
use App\Reading\Infrastructure\Doctrine\Entity\IssuePageTextEntity;
use App\Reading\Infrastructure\Doctrine\Entity\PublicationEntity;
use App\Reading\Infrastructure\Doctrine\Entity\PublicationIssueEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\IndexedText;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Rows are inserted through the unit of work and detached; every update is one DQL statement on its ID. */
#[AsAlias(PublicationRepositoryInterface::class)]
final readonly class PublicationRepository implements PublicationRepositoryInterface
{
    /** Keeps the lock of a library's publications apart from the other advisory locks. */
    private const int LIBRARY_LOCK_SEED = 20261229200000;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function lockLibrary(Uuid $libraryId): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new LogicException('Lock a library\'s publications inside the transaction that writes them.');
        }
        // Before any row below the library: a deletion of the library holds its row while the cascades
        // wait for them, and this writer's foreign-key checks would then wait for the deletion.
        $connection->executeQuery('SELECT 1 FROM libraries WHERE id = :library FOR KEY SHARE', ['library' => $libraryId->toString()])->free();
        // SQL because DQL has no advisory lock. Titles and issues that do not exist yet have no row to
        // lock, and what makes two files one issue is no key a unique index could hold.
        $connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:library, ' . self::LIBRARY_LOCK_SEED . '))',
            ['library' => $libraryId->toString()],
        )->free();
    }

    public function findByTitleKey(Uuid $libraryId, string $titleKey): ?Publication
    {
        return $this->publication('p.libraryId = :library AND p.titleKey = :key', ['library' => $libraryId->toString(), 'key' => $titleKey]);
    }

    public function find(Uuid $id): ?Publication
    {
        return $this->publication('p.id = :id', ['id' => $id->toString()]);
    }

    public function findByPublicId(PublicId $publicId): ?Publication
    {
        return $this->publication('p.publicId = :id', ['id' => $publicId->toString()]);
    }

    public function findIssue(Uuid $id): ?Issue
    {
        return $this->issue('i.id = :id', $id->toString());
    }

    public function findIssueByPublicId(PublicId $publicId): ?Issue
    {
        return $this->issue('i.publicId = :id', $publicId->toString());
    }

    public function findCopiesByPaths(Uuid $libraryId, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $copies = $this->copies('c.libraryId = :library AND c.path IN (:paths)', ['library' => $libraryId->toString(), 'paths' => $paths]);

        return array_combine(array_map(static fn (IssueCopy $copy): string => $copy->getPath(), $copies), $copies);
    }

    public function findCopiesByHashes(Uuid $libraryId, array $hashes): array
    {
        return $hashes === [] ? [] : $this->copies(
            'c.libraryId = :library AND c.hash IN (:hashes)',
            ['library' => $libraryId->toString(), 'hashes' => $hashes],
        );
    }

    public function findCopiesOfIssue(Uuid $issueId): array
    {
        return $this->copies('c.issueId = :issue', ['issue' => $issueId->toString()]);
    }

    public function findCovers(Uuid $publicationId, IssueKind $kind, int $pageCount): array
    {
        $rows = $this->entityManager
            ->createQuery(
                'SELECT c.issueId, c.coverFingerprint, i.issueDate, i.datePrecision, i.week, i.number, i.year, i.name FROM ' . IssueCopyEntity::class . ' c'
                . ' JOIN ' . PublicationIssueEntity::class . ' i WITH i.id = c.issueId WHERE i.publicationId = :publication AND i.kind = :kind'
                . ' AND c.pageCount = :pages AND c.coverFingerprint IS NOT NULL ORDER BY c.createdAt ASC, c.id ASC',
            )
            ->setParameters(['pages' => $pageCount, 'publication' => $publicationId->toString(), 'kind' => $kind->value])
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => [
                'issueId' => $row['issueId'],
                'designation' => self::designation($row),
                'cover' => CoverFingerprint::fromString($row['coverFingerprint']),
            ],
            array_values($rows),
        );
    }

    public function add(Publication $publication): void
    {
        $this->insert(new PublicationEntity($publication->getState()));
    }

    public function save(Publication $publication): void
    {
        $state = $publication->getState();
        $this->entityManager->createQuery(
            'UPDATE ' . PublicationEntity::class . ' p SET p.title = :title, p.titleLocked = :locked, p.rightToLeft = :rightToLeft, p.directionLocked = :directionLocked, p.updatedAt = :updated WHERE p.id = :id',
        )
            ->setParameter('title', $state->title)
            ->setParameter('locked', $state->titleLocked, Types::BOOLEAN)
            ->setParameter('rightToLeft', $state->rightToLeft, Types::BOOLEAN)
            ->setParameter('directionLocked', $state->directionLocked, Types::BOOLEAN)
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    public function addIssue(Issue $issue): void
    {
        $this->insert(new PublicationIssueEntity($issue->getState()));
    }

    public function saveIssue(Issue $issue): void
    {
        $state = $issue->getState();
        $sort = $state->designation->sortKey($state->kind);
        $this->entityManager->createQuery(
            'UPDATE ' . PublicationIssueEntity::class . ' i SET i.publicationId = :publication, i.issueDate = :date, i.datePrecision = :precision,'
            . ' i.week = :week, i.number = :number, i.year = :year, i.name = :name, i.sortDate = :sortDate, i.sortNumber = :sortNumber,'
            . ' i.designationLocked = :designationLocked, i.publicationLocked = :publicationLocked, i.updatedAt = :updated WHERE i.id = :id',
        )
            ->setParameter('publication', $state->publicationId->toString())
            ->setParameter('date', $state->designation->date?->firstDay, Types::DATE_IMMUTABLE)
            ->setParameter('precision', $state->designation->date?->precision->value)
            ->setParameter('week', $state->designation->week, Types::INTEGER)
            ->setParameter('number', $state->designation->number, Types::INTEGER)
            ->setParameter('year', $state->designation->year, Types::INTEGER)
            ->setParameter('name', $state->designation->name)
            ->setParameter('sortDate', $sort->date, Types::DATE_IMMUTABLE)
            ->setParameter('sortNumber', $sort->number, Types::INTEGER)
            ->setParameter('designationLocked', $state->designationLocked, Types::BOOLEAN)
            ->setParameter('publicationLocked', $state->publicationLocked, Types::BOOLEAN)
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    public function removeIssue(Issue $issue): void
    {
        $this->entityManager->createQuery('DELETE FROM ' . PublicationIssueEntity::class . ' i WHERE i.id = :id')
            ->setParameter('id', $issue->getId()->toString())
            ->execute();
    }

    public function addCopy(IssueCopy $copy): void
    {
        $this->insert(new IssueCopyEntity($copy->getState()));
    }

    public function saveCopy(IssueCopy $copy): void
    {
        $state = $copy->getState();
        $contents = $state->contents;
        $this->entityManager->createQuery(
            'UPDATE ' . IssueCopyEntity::class . ' c SET c.issueId = :issue, c.path = :path, c.relativePath = :relative, c.hash = :hash,'
            . ' c.size = :size, c.nameRead = :nameRead, c.condition = :condition, c.pageCount = :pageCount, c.pageSizes = :pageSizes,'
            . ' c.hasText = :hasText, c.fullyRead = :fullyRead, c.coverFingerprint = :fingerprint, c.coverImageId = :cover, c.stated = :stated, c.updatedAt = :updated WHERE c.id = :id',
        )
            ->setParameter('issue', $state->issueId->toString())
            ->setParameter('path', $state->path)
            ->setParameter('relative', $state->relativePath)
            ->setParameter('hash', $state->hash)
            ->setParameter('size', $state->size, Types::BIGINT)
            ->setParameter('nameRead', $state->nameRead, Types::BOOLEAN)
            ->setParameter('condition', $contents->condition->value)
            ->setParameter('pageCount', count($contents->pageSizes), Types::INTEGER)
            ->setParameter('pageSizes', $contents->pageSizes, Types::JSON)
            ->setParameter('hasText', $contents->hasText, Types::BOOLEAN)
            ->setParameter('fullyRead', $contents->fullyRead, Types::BOOLEAN)
            ->setParameter('fingerprint', $contents->cover?->toString())
            ->setParameter('cover', $contents->coverImageId?->toString())
            ->setParameter('stated', $contents->stated?->toArray(), Types::JSON)
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    public function removeCopy(IssueCopy $copy): void
    {
        $this->entityManager->createQuery('DELETE FROM ' . IssueCopyEntity::class . ' c WHERE c.id = :id')
            ->setParameter('id', $copy->getId()->toString())
            ->execute();
    }

    public function replaceText(IssueCopy $copy, array $pages): void
    {
        foreach ([
            'DELETE FROM ' . IssuePageTextEntity::class . ' t WHERE t.copyId = :copy',
            'DELETE FROM ' . IssueCopyRecognitionEntity::class . ' r WHERE r.copyId = :copy',
            'UPDATE ' . IssueCopyEntity::class . ' c SET c.hasRecognizedText = false WHERE c.id = :copy AND c.hasRecognizedText = true',
        ] as $former) {
            $this->entityManager->createQuery($former)->setParameter('copy', $copy->getId()->toString())->execute();
        }
        // SQL because the unit of work would insert the pages of an issue one statement each.
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO issue_page_texts (copy_id, page, text, searched)
                SELECT :copy, page.number, page.forms->>0, page.forms->>1
                FROM jsonb_array_elements(CAST(:pages AS jsonb)) WITH ORDINALITY AS page (forms, number)
                WHERE page.forms->>0 ~ '\S'
                SQL,
            ['copy' => $copy->getId()->toString(), 'pages' => array_map(static fn (string $text): array => [$text, IndexedText::ofAny($text)], $pages)],
            ['pages' => Types::JSON],
        );
    }

    private function insert(object $row): void
    {
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    /** @param array<string, string> $parameters */
    private function publication(string $condition, array $parameters): ?Publication
    {
        $row = $this->entityManager->createQuery('SELECT p FROM ' . PublicationEntity::class . ' p WHERE ' . $condition)
            ->setParameters($parameters)
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : Publication::reconstitute(new PublicationState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            libraryId: $row['libraryId'],
            titleKey: $row['titleKey'],
            title: $row['title'],
            titleLocked: $row['titleLocked'],
            rightToLeft: $row['rightToLeft'],
            directionLocked: $row['directionLocked'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        ));
    }

    private function issue(string $condition, string $id): ?Issue
    {
        $row = $this->entityManager->createQuery('SELECT i FROM ' . PublicationIssueEntity::class . ' i WHERE ' . $condition)
            ->setParameter('id', $id)
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : Issue::reconstitute(new IssueState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            libraryId: $row['libraryId'],
            publicationId: $row['publicationId'],
            kind: IssueKind::from($row['kind']),
            designation: self::designation($row),
            designationLocked: $row['designationLocked'],
            publicationLocked: $row['publicationLocked'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        ));
    }

    /** @param array<string, mixed> $row */
    private static function designation(array $row): IssueDesignation
    {
        return IssueDesignation::fromStored(
            $row['issueDate']?->format('Y-m-d'),
            $row['datePrecision'],
            $row['week'],
            $row['number'],
            $row['year'],
            $row['name'],
        );
    }

    /**
     * @param array<string, int|string|list<string>> $parameters
     *
     * @return list<IssueCopy> the oldest first
     */
    private function copies(string $condition, array $parameters): array
    {
        $rows = $this->entityManager
            ->createQuery('SELECT c FROM ' . IssueCopyEntity::class . ' c WHERE ' . $condition . ' ORDER BY c.createdAt ASC, c.id ASC')
            ->setParameters($parameters)
            ->getArrayResult();

        return array_map(self::copy(...), array_values($rows));
    }

    /** @param array<string, mixed> $row */
    private static function copy(array $row): IssueCopy
    {
        return IssueCopy::reconstitute(new IssueCopyState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            issueId: $row['issueId'],
            libraryId: $row['libraryId'],
            path: $row['path'],
            relativePath: $row['relativePath'],
            hash: $row['hash'],
            size: (int) $row['size'],
            nameRead: $row['nameRead'],
            contents: new IssueContents(
                condition: CopyCondition::from($row['condition']),
                pageSizes: $row['pageSizes'],
                hasText: $row['hasText'],
                cover: $row['coverFingerprint'] === null ? null : CoverFingerprint::fromString($row['coverFingerprint']),
                coverImageId: $row['coverImageId'],
                fullyRead: $row['fullyRead'],
                stated: $row['stated'] === null ? null : StatedIssue::fromStored($row['stated']),
            ),
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        ));
    }
}
