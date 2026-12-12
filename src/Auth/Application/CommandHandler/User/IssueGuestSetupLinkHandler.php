<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\IssueGuestSetupLinkCommand;
use App\Auth\Application\DTO\GuestSetupLink;
use App\Auth\Application\Exception\NotAGuestAccountException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Application\Service\GuestSetupLinks;
use App\Auth\Application\Service\UserLookup;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Replaces a guest's setup link and their sign-in: the earlier link stops working, and the
 * guest's passkeys, password and TOTP are removed and their sessions end, their WebSocket
 * connections closed once the change has committed. A member account is refused, since the
 * link would remove its sign-in.
 */
final readonly class IssueGuestSetupLinkHandler
{
    public function __construct(
        private UserLookup $userLookup,
        private GuestSetupLinks $links,
        private CredentialChangeRevoker $credentialChangeRevoker,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @throws UserNotFoundException     when no user has the email address or public ID
     * @throws NotAGuestAccountException when the account is not a guest account
     */
    #[AsMessageHandler]
    public function __invoke(IssueGuestSetupLinkCommand $command): GuestSetupLink
    {
        $guest = $this->userLookup->byIdentifier($command->identifier);
        if (!$guest->isGuest()) {
            throw NotAGuestAccountException::forIdentifier($command->identifier);
        }

        [$link, $sessions] = $this->transaction->run(fn (): array => $this->links->issue($guest));
        $this->credentialChangeRevoker->closeConnections($sessions);

        return $link;
    }
}
