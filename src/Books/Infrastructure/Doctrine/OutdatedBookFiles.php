<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine;

use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Infrastructure\Doctrine\Entity\BookFileEntity;
use App\Library\Application\Port\OutdatedBookFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(OutdatedBookFilesInterface::class)]
final readonly class OutdatedBookFiles implements OutdatedBookFilesInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function paths(Uuid $libraryId): array
    {
        return $this->entityManager
            ->createQuery('SELECT f.path FROM ' . BookFileEntity::class . ' f WHERE f.libraryId = :library AND f.condition = :readable AND f.rulesVersion <> :rules')
            ->setParameters(['library' => $libraryId->toString(), 'readable' => BookCondition::Readable->value, 'rules' => PreparedBooksInterface::VERSION])
            ->getSingleColumnResult();
    }
}
