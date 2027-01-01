<?php

declare(strict_types=1);

namespace App\Library\Application\Service;

use App\Library\Application\Port\KeptLibraryFoldersInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deletes the folders of kept libraries that do not exist: of one that was just deleted, of one whose
 * creation failed, and of those for which a process ended before it came to this.
 */
final readonly class AbandonedLibraryFolders
{
    public function __construct(
        private LibraryRepositoryInterface $libraries,
        private KeptLibraryFoldersInterface $folders,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Runs outside a transaction. A failure is logged, not thrown: what the caller did stays done,
     * and the next creation or deletion of a kept library tries again.
     */
    public function delete(): void
    {
        // A public ID is given once, so a folder without a library stays without one after the lock is gone.
        foreach ($this->attempt(fn (): array => $this->transaction->run($this->abandoned(...))) ?? [] as $library) {
            $this->attempt(fn () => $this->folders->remove($library));
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $step
     *
     * @return T|null
     */
    private function attempt(callable $step): mixed
    {
        try {
            return $step();
        } catch (Throwable $exception) {
            $this->logger->error('The folder of a library that does not exist stays in the storage; the next kept library that is created or deleted tries again', [
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /** @return list<PublicId> */
    private function abandoned(): array
    {
        $this->libraries->lockKeptFolders();
        $folders = $this->folders->all();
        $known = array_map(
            static fn (Library $library): string => $library->getPublicId()->toString(),
            $this->libraries->findAllOrdered(),
        ) |> array_flip(...);

        return array_filter($folders, static fn (PublicId $folder): bool => !isset($known[$folder->toString()]))
            |> array_values(...);
    }
}
