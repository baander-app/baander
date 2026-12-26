<?php

declare(strict_types=1);

namespace App\Library\Application\CommandHandler;

use App\Library\Application\Command\DeleteLibraryCommand;
use App\Library\Application\Exception\LibraryNotFoundException;
use App\Library\Application\Service\LibraryLookup;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Media\Application\Port\LibraryImagesInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes a library, for the admin panel and `app:library:delete`.
 *
 * The foreign keys delete 100,000 songs in 16 seconds, in which a web worker answers nobody else:
 * PostgreSQL I/O does not yield. The albums therefore go in short steps with a pause after each.
 * A deletion that is interrupted leaves a library with fewer albums, and deleting it again goes on.
 */
final readonly class DeleteLibraryHandler
{
    private const float PAUSE_SECONDS = 0.005;

    public function __construct(
        private LibraryLookup $lookup,
        private LibraryRepositoryInterface $libraries,
        private LibraryImagesInterface $images,
        private SleeperInterface $sleeper,
    ) {
    }

    /** @throws LibraryNotFoundException */
    #[AsMessageHandler]
    public function __invoke(DeleteLibraryCommand $command): void
    {
        // Unrestricted: the delete route and `app:library:delete` are administrator-only.
        $library = $this->lookup->byIdentifier($command->library, LibraryReadScope::unrestricted());
        $imagePaths = $this->images->paths($library->getId());
        while ($this->libraries->deleteSomeAlbums($library->getId())) {
            $this->sleeper->sleep(self::PAUSE_SECONDS);
        }
        $this->libraries->delete($library);
        $this->images->deleteFiles($imagePaths);
    }
}
