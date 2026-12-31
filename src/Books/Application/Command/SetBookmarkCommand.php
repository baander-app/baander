<?php

declare(strict_types=1);

namespace App\Books\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class SetBookmarkCommand
{
    /** @param string|null $note null leaves a stored note as it is, and an empty one removes it */
    public function __construct(
        public Uuid $member,
        public PublicId $book,
        public LibraryReadScope $scope,
        public int $section,
        public int $character,
        public ?string $note,
    ) {
    }
}
