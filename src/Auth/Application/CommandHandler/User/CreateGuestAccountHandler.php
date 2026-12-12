<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\CreateGuestAccountCommand;
use App\Auth\Application\DTO\GuestSetupLink;
use App\Auth\Application\Service\GuestSetupLinks;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Library\Application\Command\GrantLibraryAccessCommand;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Creates a guest account with its first setup link, in one transaction with its library
 * grants: a library that does not exist creates nothing.
 */
final readonly class CreateGuestAccountHandler
{
    public function __construct(
        private UserRepositoryInterface $users,
        private GuestSetupLinks $links,
        private TransactionPortInterface $transaction,
        private MessageBusInterface $bus,
    ) {
    }

    /** @throws NotFoundException when no library has one of the public IDs or slugs */
    #[AsMessageHandler]
    public function __invoke(CreateGuestAccountCommand $command): GuestSetupLink
    {
        $guest = User::createGuest($command->name, $command->expiry->after(new DateTimeImmutable()));

        // A new account has no session, so the link's revocation has nothing to close.
        [$link] = $this->transaction->run(function () use ($guest, $command): array {
            $this->users->save($guest);
            foreach ($command->libraries as $library) {
                $this->grant($guest, $library);
            }

            return $this->links->issue($guest);
        });

        return $link;
    }

    private function grant(User $guest, string $library): void
    {
        try {
            $this->bus->dispatch(new GrantLibraryAccessCommand($guest->getPublicId()->toString(), $library));
        } catch (HandlerFailedException $failure) {
            throw HandlerFailure::cause($failure);
        }
    }
}
