<?php

declare(strict_types=1);

namespace App\Library\Application\CommandHandler;

use App\Library\Application\Command\CreateLibraryCommand;
use App\Library\Application\Exception\InvalidLibraryTypeException;
use App\Library\Application\Exception\KeptLibraryFolderException;
use App\Library\Application\Exception\LibraryRootOverlapsException;
use App\Library\Application\Exception\LibraryRootReservedException;
use App\Library\Application\Exception\LibrarySlugTakenException;
use App\Library\Application\Port\KeptLibraryFoldersInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Application\Service\AbandonedLibraryFolders;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Creates a library, for the admin panel and `app:library:create`, and grants the named user access. */
final readonly class CreateLibraryHandler
{
    public function __construct(
        private LibraryRepositoryInterface $libraryRepository,
        private LibraryAccessPortInterface $libraryAccess,
        private TransactionPortInterface $transaction,
        private KeptLibraryFoldersInterface $keptFolders,
        private AbandonedLibraryFolders $abandonedFolders,
    ) {
    }

    /**
     * @throws InvalidInputException        when a field is invalid
     * @throws LibrarySlugTakenException    when another library has the slug
     * @throws LibraryRootOverlapsException when the root lies inside another library's root or contains it
     * @throws LibraryRootReservedException when the root lies inside the folder of the kept libraries or contains it
     * @throws KeptLibraryFolderException   when the folder of a kept library cannot be made
     */
    #[AsMessageHandler]
    public function __invoke(CreateLibraryCommand $command): Library
    {
        $library = $this->library($command);

        if ($this->libraryRepository->findBySlug($library->getSlug()) !== null) {
            throw LibrarySlugTakenException::forSlug($library->getSlug()->toString());
        }

        $this->refuseOverlappingRoot($library);

        try {
            $this->transaction->run(fn () => $this->save($library, $command->grantTo));
        } finally {
            if ($library->isKept()) {
                $this->abandonedFolders->delete();
            }
        }

        return $library;
    }

    private function save(Library $library, ?Uuid $grantTo): void
    {
        if ($library->isKept()) {
            $this->libraryRepository->lockKeptFolders();
            $this->keptFolders->make($library->getPublicId());
        }
        $this->libraryRepository->save($library);

        if ($grantTo !== null) {
            $this->libraryAccess->grant($grantTo, $library->getId());
        }
    }

    /**
     * A file under two library roots would belong to both libraries. Roots compare by their real
     * paths, so a symlink cannot hide an overlap; a root contains another only on a `/` boundary.
     */
    private function refuseOverlappingRoot(Library $library): void
    {
        $root = self::comparable($library->getPath()->toString());
        $keptRoot = $this->keptFolders->root()->toString();
        if (!$library->isKept() && self::overlap($root, self::comparable($keptRoot))) {
            throw LibraryRootReservedException::with($library->getPath()->toString(), $keptRoot);
        }

        foreach ($this->libraryRepository->findAllOrdered() as $other) {
            if (self::overlap($root, self::comparable($other->getPath()->toString()))) {
                throw LibraryRootOverlapsException::with(
                    $library->getPath()->toString(),
                    $other->getSlug()->toString(),
                    $other->getPath()->toString(),
                );
            }
        }
    }

    private static function overlap(string $root, string $other): bool
    {
        return self::contains($root, $other) || self::contains($other, $root);
    }

    /** Whether $path is $root or lies under it; a root resolved to `/` contains every path. */
    private static function contains(string $root, string $path): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    /** The real path. What does not exist yet stays as written, below the real path of the folder that does. */
    private static function comparable(string $path): string
    {
        $missing = '';
        while (($real = realpath($path)) === false) {
            $missing = strrchr($path, '/') . $missing;
            $path = dirname($path);
        }

        return rtrim($real, '/') . $missing ?: '/';
    }

    private function library(CreateLibraryCommand $command): Library
    {
        $type = LibraryType::tryFrom($command->type) ?? throw InvalidLibraryTypeException::forType($command->type);
        $filesystemType = FilesystemType::tryFrom($command->filesystemType) ?? throw new InvalidInputException(sprintf(
            'Invalid filesystem type "%s". Allowed: %s.',
            $command->filesystemType,
            implode(', ', array_column(FilesystemType::cases(), 'value')),
        ));

        if ($command->kept && $command->path !== null) {
            throw new InvalidInputException('Bånder makes the folder of a library that it keeps itself. Leave the path out.');
        }

        try {
            $slug = $command->slug !== null ? new LibrarySlug($command->slug) : LibrarySlug::fromName($command->name);

            return $command->kept
                ? Library::createKept($command->name, $slug, $this->keptFolders->root(), $type, $command->sortOrder)
                : Library::create($command->name, $slug, new LibraryPath($command->path ?? ''), $type, $filesystemType, $command->sortOrder);
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidInputException($exception->getMessage(), previous: $exception);
        }
    }
}
