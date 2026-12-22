<?php

declare(strict_types=1);

namespace App\Library\Application\CommandHandler;

use App\Auth\Application\Port\UserIdentifierResolverInterface;
use App\Library\Application\Command\RevokeLibraryAccessCommand;
use App\Library\Application\DTO\LibraryAccess;
use App\Library\Application\Exception\LibraryNotFoundException;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Application\Service\LibraryLookup;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\LibraryAccessRevocationParticipantInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stops a user seeing a library, for the admin user page and `app:library:member:revoke`.
 * Revoking access the user lacks changes nothing. The user's next request is refused; signed
 * media URLs already issued stay valid until they expire. Revocation participants stop the work
 * that depends on that access in the same transaction, so a failure rolls the revocation back.
 */
final readonly class RevokeLibraryAccessHandler
{
    /** @param iterable<LibraryAccessRevocationParticipantInterface> $participants */
    public function __construct(
        private UserIdentifierResolverInterface $users,
        private LibraryLookup $lookup,
        private LibraryAccessPortInterface $access,
        private TransactionPortInterface $transaction,
        #[AutowireIterator(LibraryAccessRevocationParticipantInterface::class)]
        private iterable $participants,
    ) {
    }

    /**
     * @throws NotFoundException        when no user has the public ID or email address
     * @throws LibraryNotFoundException when no library has the public ID or slug
     */
    #[AsMessageHandler]
    public function __invoke(RevokeLibraryAccessCommand $command): LibraryAccess
    {
        $userId = preg_match(PublicId::REGEX, $command->user) === 1
            ? $this->users->userIdByPublicId(new PublicId($command->user))
            : $this->users->userId($command->user);
        // Unrestricted: the revoke route and `app:library:member:revoke` are administrator-only.
        $library = $this->lookup->byIdentifier($command->library, LibraryReadScope::unrestricted());

        $this->transaction->run(function () use ($userId, $library): void {
            $this->access->revoke($userId, $library->getId());
            foreach ($this->participants as $participant) {
                $participant->libraryAccessRevoked($userId, $library->getId());
            }
        });

        return new LibraryAccess($library, granted: false);
    }
}
