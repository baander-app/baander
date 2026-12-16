<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\ResendEmailVerificationCommand;
use App\Auth\Application\DTO\IssuedEmailVerificationToken;
use App\Auth\Application\Port\EmailVerificationResendThrottleInterface;
use App\Auth\Application\Service\EmailVerificationIssuer;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends a signed-in user a new verification link, replacing the one sent earlier.
 *
 * The caller answers the same whatever happens here: nothing is sent for a verified address,
 * an account whose access ended or was deleted, or a user over the per-user limit.
 *
 * The link is issued for the user as read under its row's FOR NO KEY UPDATE lock (lockAndFind()),
 * which every writer of a user's token rows takes first, so a resend that waited for an email
 * change sends its link for the address that change left pending.
 */
final readonly class ResendEmailVerificationHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private EmailVerificationResendThrottleInterface $throttle,
        private EmailVerificationIssuer $verification,
        private TransactionPortInterface $transaction,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(ResendEmailVerificationCommand $command): void
    {
        $userId = Uuid::fromString($command->userId);
        if (!$this->throttle->tryAcquire($userId)) {
            return;
        }

        [$user, $issued] = $this->transaction->run(
            /** @return array{User|null, IssuedEmailVerificationToken|null} */
            function () use ($userId): array {
                $user = $this->userRepository->lockAndFind($userId);

                return [$user, $user === null ? null : $this->verification->issue($user)];
            },
        );
        if ($user !== null) {
            $this->verification->deliver($user, $issued);
        }
    }
}
