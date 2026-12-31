<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Runs a member's write about a whole title in one transaction that locks the account and then the title. */
final readonly class MemberPublicationWrite
{
    public function __construct(
        private ReadingPositionStoreInterface $positions,
        private ReadingCatalogReadInterface $catalog,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(Uuid): T $write takes the title's ID
     *
     * @return T
     *
     * @throws NotFoundException when the account is gone or the member does not see the title
     */
    public function of(Uuid $member, PublicId $publication, LibraryReadScope $scope, callable $write): mixed
    {
        return $this->transaction->run(function () use ($member, $publication, $scope, $write): mixed {
            if (!$this->positions->holdMember($member)) {
                throw new NotFoundException('The member no longer exists.');
            }
            $id = $this->positions->holdPublication($publication);
            if ($id === null || $this->catalog->publication($publication, $scope, $member) === null) {
                throw ReadingNotFoundException::publication($publication);
            }

            return $write($id);
        });
    }
}
