<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Auth\Domain\Model\User;
use App\Shared\Application\Port\AccountDepartureFollowUpInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;

/** Runs the account departure follow-ups after the commit that ended the access of a user. That stands whatever they do. */
final readonly class DepartureFollowUps
{
    /** @param iterable<AccountDepartureFollowUpInterface> $followUps */
    public function __construct(
        #[AutowireIterator(AccountDepartureFollowUpInterface::class)]
        private iterable $followUps,
        private LoggerInterface $logger,
    ) {
    }

    public function run(User $user): void
    {
        foreach ($this->followUps as $followUp) {
            try {
                $followUp->departed($user->getId());
            } catch (Throwable $failure) {
                $this->logger->warning(
                    'An account departure follow-up failed after the access of user "{user}" had ended, which it did all the same.',
                    ['user' => $user->getPublicId()->toString(), 'exception' => $failure],
                );
            }
        }
    }
}
