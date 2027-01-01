<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine;

use App\Auth\Application\Port\EmailReachInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(EmailReachInterface::class)]
final readonly class EmailReach implements EmailReachInterface
{
    public function __construct(private UserRepositoryInterface $users) {}

    public function isReachable(Uuid $user): bool
    {
        $account = $this->users->findByUuid($user);

        return $account?->getEmail() !== null && $account->isEmailVerified();
    }
}
