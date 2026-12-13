<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\DisableExpiredGuestAccountsCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Exception\ServiceUnavailableException;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

/**
 * Disables the guest accounts whose expiry has passed, each the way an administrator's disable
 * does, so their sessions end and their WebSocket connections close. The disable checks the
 * expiry again under the user row's lock, so a guest extended in the meantime stays enabled.
 *
 * A guest whose disable fails is logged and skipped: the query returns the longest expired first,
 * so a guest that fails on every run would otherwise keep every later guest enabled. A run with
 * any failure throws ServiceUnavailableException after the loop, so the scheduler and the console
 * record it as failed.
 */
final readonly class DisableExpiredGuestAccountsHandler
{
    public function __construct(
        private UserRepositoryInterface $users,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int how many guest accounts it disabled
     *
     * @throws ServiceUnavailableException when the disable of one or more guests failed; its details count the disabled guests and list the failed guests' public IDs
     */
    #[AsMessageHandler]
    public function __invoke(DisableExpiredGuestAccountsCommand $command): int
    {
        $now = new DateTimeImmutable();
        $disabled = 0;
        /** @var array<string, Throwable> $failures by the guest's public ID */
        $failures = [];
        foreach ($this->users->findExpiredGuestPublicIds($now) as $guestId) {
            $guest = $guestId->toString();
            try {
                $disabled += $this->disable($guest, $now) ? 1 : 0;
            } catch (Throwable $failure) {
                $this->logger->error(
                    'Disabling the expired guest account "{guest}" failed.',
                    ['guest' => $guest, 'exception' => $failure],
                );
                $failures[$guest] = $failure;
            }
        }

        if ($failures !== []) {
            throw $this->failedRun($disabled, $failures);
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

    /** @param non-empty-array<string, Throwable> $failures by the guest's public ID */
    private function failedRun(int $disabled, array $failures): ServiceUnavailableException
    {
        $failed = array_keys($failures);

        return new ServiceUnavailableException(
            sprintf(
                'Disabled %d expired guest account(s); disabling %d failed: %s. The log names each failure.',
                $disabled,
                count($failed),
                implode(', ', $failed),
            ),
            ['disabled' => $disabled, 'failed' => $failed],
            $failures[$failed[0]],
        );
    }
}
