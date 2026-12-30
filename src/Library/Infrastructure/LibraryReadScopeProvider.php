<?php

declare(strict_types=1);

namespace App\Library\Infrastructure;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Auth\Application\Port\CurrentUserAuthorityReader;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class LibraryReadScopeProvider implements LibraryReadScopeProviderInterface
{
    public function __construct(
        private Security $security,
        private LibraryAccessPortInterface $access,
        private CurrentUserAuthorityReader $authorities,
    ) {}

    public function forUser(Uuid $userId): LibraryReadScope
    {
        $authority = $this->authorities->read($userId);
        if ($authority === null || $authority->disabled) {
            return LibraryReadScope::none();
        }
        if ($authority->isAdministrator() && $this->requestReadsAllLibraries($userId)) {
            return LibraryReadScope::unrestricted();
        }

        return LibraryReadScope::restricted(array_map(Uuid::fromString(...), $this->access->getUserLibraryIds($userId)));
    }

    /**
     * A request authenticated as this user reads as an administrator only when its token does: one
     * delegated to another client than a television authenticates them with ROLE_USER alone.
     * Work outside such a request, such as a signed media fetch, reads the stored roles.
     */
    private function requestReadsAllLibraries(Uuid $userId): bool
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface || $user->getId() !== $userId->toString()) {
            return true;
        }

        return $this->tokenReadsAllLibraries();
    }

    private function tokenReadsAllLibraries(): bool
    {
        return $this->security->isGranted('ROLE_ADMIN') || $this->security->isGranted(LibraryReadScope::UNRESTRICTED_ROLE);
    }

    public function current(): LibraryReadScope
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return LibraryReadScope::none();
        }
        try {
            $userId = Uuid::fromString($user->getId());
        } catch (\InvalidArgumentException) {
            return LibraryReadScope::none();
        }
        if ($this->tokenReadsAllLibraries()) {
            return LibraryReadScope::unrestricted();
        }
        return LibraryReadScope::restricted(array_map(Uuid::fromString(...), $this->access->getUserLibraryIds($userId)));
    }
}
