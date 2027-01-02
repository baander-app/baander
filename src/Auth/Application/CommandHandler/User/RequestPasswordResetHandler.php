<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\RequestPasswordResetCommand;
use App\Auth\Application\Port\PasswordResetDeliveryInterface;
use App\Auth\Application\Port\PasswordResetRequestThrottleInterface;
use App\Auth\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Auth\Application\Service\ResponseFloor;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Issues a password reset token for the account that has the requested address and sends it
 * there. The caller answers the same whatever happens here, and no sooner than a fixed time after
 * the lookup began (ResponseFloor), so the timing does not reveal which addresses have accounts.
 * Nor does the work after the answer: an email is prepared for an unknown address as well.
 *
 * The token is issued under the user's row lock (lockAndFind()), which every writer of a user's
 * token rows takes first, and only while the locked copy still has the requested address. An
 * email change that committed after the lookup therefore either removed the token it finds, or
 * leaves the request nothing to issue, and no token outlives the address it was sent to. The link
 * is sent once the token's transaction has committed.
 */
final class RequestPasswordResetHandler
{
    /**
     * @param int $tokenLifetimeMinutes how long an issued token can be redeemed (PASSWORD_RESET_EXPIRE)
     */
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly PasswordResetTokenRepositoryInterface $passwordResetTokenRepository,
        private readonly PasswordResetRequestThrottleInterface $throttle,
        private readonly PasswordResetDeliveryInterface $delivery,
        private readonly TransactionPortInterface $transaction,
        private readonly ResponseFloor $responseFloor,
        private readonly int $tokenLifetimeMinutes,
    ) {
        if ($tokenLifetimeMinutes < 1) {
            throw new \InvalidArgumentException('The password reset token lifetime must be at least one minute.');
        }
    }

    #[AsMessageHandler]
    public function __invoke(RequestPasswordResetCommand $command): void
    {
        // Charge the address before looking it up, so known and unknown addresses
        // consume the same allowance. The caller answers both outcomes identically.
        if (!$this->throttle->tryAcquire($command->getEmail())) {
            return;
        }

        $this->responseFloor->hold(function () use ($command): void {
            $user = $this->userRepository->findByEmail($command->getEmail());
            $issued = $user === null ? null : $this->transaction->run(fn (): ?array => $this->issue($user->getId(), $command->getEmail()));
            if ($issued === null) {
                $this->delivery->rehearse($command->getEmail(), $this->expiry());
            } else {
                $this->delivery->deliver(...$issued);
            }
        });
    }

    /**
     * The token is tied to the account, not the address: it ends with the account and with any
     * change of its email or password. Only its hash is stored, so the raw token exists only here
     * and in the delivery. It must never reach a domain event: events are stored in the outbox.
     *
     * @return array{User, string, \DateTimeImmutable}|null the locked user, the raw token and its
     *                                                      expiry; null when the account was or is being
     *                                                      deleted, or no longer has the address
     */
    private function issue(Uuid $userId, Email $address): ?array
    {
        $user = $this->userRepository->lockAndFind($userId);
        $current = $user?->getEmail();
        if ($user === null || $user->isBeingDeleted() || $current === null || !Email::fromString($current)->equals($address)) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = $this->expiry();
        $this->passwordResetTokenRepository->issue($user->getId(), $token, $expiresAt);

        return [$user, $token, $expiresAt];
    }

    private function expiry(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('+%d minutes', $this->tokenLifetimeMinutes));
    }
}
