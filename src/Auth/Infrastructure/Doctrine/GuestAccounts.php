<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine;

use App\Auth\Application\Port\GuestAccountsInterface;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(GuestAccountsInterface::class)]
final readonly class GuestAccounts implements GuestAccountsInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function isGuest(Uuid $userId): bool
    {
        $rows = $this->entityManager->createQuery('SELECT u.guest FROM ' . UserEntity::class . ' u WHERE u.id = :id')
            ->setParameter('id', $userId->toString())
            ->getArrayResult();

        return (array_first($rows)['guest'] ?? false) === true;
    }
}
