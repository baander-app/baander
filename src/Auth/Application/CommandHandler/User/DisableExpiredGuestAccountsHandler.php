<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\DisableExpiredGuestAccountsCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\HandlerFailure;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Disables the guest accounts whose expiry has passed, each the way an administrator's disable
 * does, so their sessions end and their WebSocket connections close. The disable checks the
 * expiry again under the user row's lock, so a guest extended in the meantime stays enabled.
 */
final readonly class DisableExpiredGuestAccountsHandler
{
    public function __construct(
        private UserRepositoryInterface $users,
        private MessageBusInterface $bus,
    ) {
    }

    /** @return int how many guest accounts it disabled */
    #[AsMessageHandler]
    public function __invoke(DisableExpiredGuestAccountsCommand $command): int
    {
        $now = new DateTimeImmutable();
        $disabled = 0;
        foreach ($this->users->findExpiredGuestPublicIds($now) as $guestId) {
            $disabled += $this->disable($guestId->toString(), $now) ? 1 : 0;
        }

        return $disabled;
    }

    private function disable(string $guestId, DateTimeImmutable $now): bool
    {
        try {
            $envelope = $this->bus->dispatch(new DisableUserCommand($guestId, onlyIfGuestExpiredAt: $now));
        } catch (HandlerFailedException $failure) {
            throw HandlerFailure::cause($failure);
        }

        $guest = $envelope->last(HandledStamp::class)?->getResult();

        return $guest instanceof User && $guest->isDisabled();
    }
}
