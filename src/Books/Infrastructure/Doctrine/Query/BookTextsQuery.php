<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Query;

use App\Books\Application\Port\BookTextsInterface;
use App\Books\Domain\ValueObject\SectionText;
use App\Books\Infrastructure\Doctrine\Entity\BookSectionTextEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(BookTextsInterface::class)]
final readonly class BookTextsQuery implements BookTextsInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function of(Uuid $file, ?array $sections = null): array
    {
        $rows = $this->entityManager
            ->createQuery('SELECT t.section, t.text, t.blocks FROM ' . BookSectionTextEntity::class . ' t WHERE t.fileId = :file'
                . ($sections === null ? '' : ' AND t.section IN (:sections)') . ' ORDER BY t.section')
            ->execute(['file' => $file->toString()] + ($sections === null ? [] : ['sections' => $sections]));

        return array_column(array_map(static fn (array $row): array => [
            'section' => $row['section'],
            'text' => new SectionText($row['text'], $row['blocks']),
        ], $rows), 'text', 'section');
    }
}
