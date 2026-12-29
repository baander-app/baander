<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class SetBookFinishedCommand
{
    /** @param bool $finished false forgets the place too */
    public function __construct(
        public Uuid $member,
        public PublicId $book,
        public LibraryReadScope $scope,
        public bool $finished,
    ) {}
}
