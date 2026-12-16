<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\ChangeOwnEmailCommand;
use App\Auth\Application\DTO\IssuedEmailVerificationToken;
use App\Auth\Application\Exception\StepUpFailedException;
use App\Auth\Application\Exception\StepUpRateLimitedException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\EmailVerificationIssuer;
use App\Auth\Application\Service\StepUpVerifier;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The user's own email change. Step-up comes first, so neither the change nor its refusals
 * answer a session that cannot prove the user is present.
 *
 * The new address is held as pending and sent a verification link; the account keeps its
 * address until that link is used (VerifyEmailHandler). Whether another account uses the new
 * address is not checked here, so the request does the same work and gets the same answer
 * either way; the link fails if the address is taken when it is used. Saving a different
 * pending address ends the link sent for the earlier one.
 *
 * Step-up checks the user as read before the transaction. The change is made on the user as
 * read under its row's FOR NO KEY UPDATE lock (lockAndFind()), which every writer of a user's
 * token rows takes before it touches them, and the link is issued for and sent to that copy. An
 * account deleted while the lock waited is reported as not found.
 */
final readonly class ChangeOwnEmailHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private StepUpVerifier $stepUp,
        private EmailVerificationIssuer $verification,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @throws StepUpFailedException      when the step-up proof does not confirm the user
     * @throws StepUpRateLimitedException when the account has used up its step-up attempts
     * @throws UserNotFoundException      when the account is gone, also when its deletion committed while the change waited
     * @throws \InvalidArgumentException  when the new address is not a valid email address
     */
    #[AsMessageHandler]
    public function __invoke(ChangeOwnEmailCommand $command): void
    {
        $userId = Uuid::fromString($command->userId);
        $user = $this->userRepository->findByUuid($userId) ?? throw UserNotFoundException::forIdentifier($command->userId);

        $this->stepUp->verify($user, $command->stepUp);
        $address = new Email($command->email);

        [$locked, $issued] = $this->transaction->run(
            /** @return array{User, IssuedEmailVerificationToken|null} */
            function () use ($userId, $command, $address): array {
                $locked = $this->userRepository->lockAndFind($userId) ?? throw UserNotFoundException::forIdentifier($command->userId);
                $locked->requestEmailChange($address);
                $this->userRepository->save($locked);

                // Asking for the current address drops the pending change and sends nothing.
                return [$locked, $locked->getPendingEmail() === null ? null : $this->verification->issue($locked)];
            },
        );
        $this->verification->deliver($locked, $issued);
    }
}
