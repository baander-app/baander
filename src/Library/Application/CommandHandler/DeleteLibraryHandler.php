<?php

declare(strict_types=1);

namespace App\Library\Application\CommandHandler;

use App\Library\Application\Command\DeleteLibraryCommand;
use App\Library\Application\Exception\LibraryNotFoundException;
use App\Library\Application\Service\LibraryDeletion;
use App\Library\Application\Service\LibraryLookup;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Deletes a library, for the admin panel and `app:library:delete`. */
final readonly class DeleteLibraryHandler
{
    public function __construct(
        private LibraryLookup $lookup,
        private LibraryDeletion $deletion,
    ) {
    }

    /** @throws LibraryNotFoundException */
    #[AsMessageHandler]
    public function __invoke(DeleteLibraryCommand $command): void
    {
        // Unrestricted: the delete route and `app:library:delete` are administrator-only.
        $this->lookup->byIdentifier($command->library, LibraryReadScope::unrestricted()) |> $this->deletion->delete(...);
    }
}
