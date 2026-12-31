<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Marks the issues of a title as read that the member has not read. */
final readonly class MarkPublicationReadCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $publication,
        public LibraryReadScope $scope,
    ) {
    }
}
