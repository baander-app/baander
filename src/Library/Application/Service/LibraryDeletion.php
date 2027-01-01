<?php

declare(strict_types=1);

namespace App\Library\Application\Service;

use App\Library\Application\Exception\LibraryBusyException;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Media\Application\Port\LibraryImagesInterface;
use App\Shared\Application\Exception\DeletionInterruptedException;
use App\Shared\Application\Port\LibraryDeletionParticipantInterface;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;

/**
 * Deletes a library in short transactions with a pause after each: the titles of each context, then the pictures,
 * the file index and the library itself. Until a transaction ends, nobody writes about the titles that it deletes, nor
 * to a playlist or a party with one of them.
 *
 * A claim keeps scans and imports away, which would file the titles again. It ends the claim of whoever holds the
 * library, a deletion whose process died included, and lapses like theirs.
 * A deletion that is interrupted leaves a library with fewer titles, and deleting it again goes on.
 */
final readonly class LibraryDeletion
{
    /** @param iterable<LibraryDeletionParticipantInterface> $participants */
    public function __construct(
        private LibraryRepositoryInterface $libraries,
        private LibraryFileIndexRepositoryInterface $files,
        private LibraryImagesInterface $images,
        private DeletionTransaction $deletions,
        private DeletionInParts $parts,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private AbandonedLibraryFolders $abandonedFolders,
        #[AutowireIterator(LibraryDeletionParticipantInterface::class)]
        private iterable $participants,
    ) {
    }

    /**
     * Runs outside a transaction.
     *
     * @throws DeletionInterruptedException when other transactions were in the way all the time
     * @throws LibraryBusyException         when another deletion took the library over
     */
    public function delete(Library $library): void
    {
        $claim = new Uuid();
        DeletionInterruptedException::guard($library->getName(), function () use ($library, $claim): void {
            $this->claim($library->getId(), $claim);
            try {
                $this->deleteAll($library, $this->renewal($claim));
            } catch (Throwable $failure) {
                $this->release($library->getId(), $claim);

                throw $failure;
            }
        });
        if ($library->isKept()) {
            $this->abandonedFolders->delete();
        }
    }

    private function deleteAll(Library $library, LibraryClaimRenewal $claim): void
    {
        $id = $library->getId();
        foreach ($this->participants as $participant) {
            $this->inParts($library, $claim, fn (int $most): bool => $this->deleteTitles($participant, $id, $most));
        }
        $this->inParts($library, $claim, fn (int $most): bool => $this->deletePictures($id, $most));
        $this->inParts($library, $claim, fn (int $most): bool => $this->deletions->ofSomeTitles(fn (): \Closure => fn (): bool => $this->files->deleteSome($id, $most)) === true);
        $this->deletions->ofTitles(function () use ($library): \Closure {
            $this->libraries->lockForDeletion($library->getId());

            return fn () => $this->libraries->delete($library);
        });
    }

    /** @param \Closure(int): bool $deleteSome */
    private function inParts(Library $library, LibraryClaimRenewal $claim, \Closure $deleteSome): void
    {
        $this->parts->run(function (int $most) use ($library, $claim, $deleteSome): bool {
            $holder = $claim->renew() ? null : $this->libraries->liveClaimKind($library->getId());
            if ($holder !== null) {
                throw LibraryBusyException::heldBy($library->getName(), $holder);
            }

            return $deleteSome($most);
        });
    }

    private function deleteTitles(LibraryDeletionParticipantInterface $participant, Uuid $libraryId, int $most): bool
    {
        return $this->deletions->ofSomeTitles(static function () use ($participant, $libraryId, $most): ?\Closure {
            $delete = $participant->lockSome($libraryId, $most);

            return $delete === null ? null : static function () use ($delete): bool {
                $delete();

                return true;
            };
        }) === true;
    }

    /** The files go after the commit, so a crash must not bring their records back. */
    private function deletePictures(Uuid $libraryId, int $most): bool
    {
        $paths = $this->deletions->ofTitles(fn (): \Closure => fn (): array => $this->images->deleteSome($libraryId, $most)) ?? [];
        $this->images->deleteFiles($paths);

        return $paths !== [];
    }

    private function claim(Uuid $libraryId, Uuid $claim): void
    {
        $take = fn (): bool => $this->libraries->claimDelete($libraryId, $claim, LibraryScanClaims::DEFAULT_LEASE_SECONDS)->claimed;
        $this->deletions->beforeTitles(function () use ($libraryId, $take): void {
            if (!$take()) {
                $this->libraries->releaseClaim($libraryId, evenIfLive: true);
                $take();
            }
        });
    }

    private function renewal(Uuid $claim): LibraryClaimRenewal
    {
        return new LibraryClaimRenewal(
            $this->libraries,
            $this->clock,
            $claim,
            LibraryScanClaims::DEFAULT_LEASE_SECONDS,
            LibraryScanClaims::RENEWAL_INTERVAL_SECONDS,
            renewedAt: $this->clock->now(),
        );
    }

    private function release(Uuid $libraryId, Uuid $claim): void
    {
        try {
            $this->libraries->endDeleteClaim($claim);
        } catch (Throwable $exception) {
            $this->logger->error('The claim of the deletion of a library was not released; it lapses with its lease, and deleting the library again takes it over', [
                'library_id' => $libraryId->toString(),
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
