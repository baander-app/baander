<?php

declare(strict_types=1);

namespace App\Books\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class AddHighlightCommand
{
    /**
     * @param int    $end   the character behind the passage
     * @param string $color the value of a MarkColor
     */
    public function __construct(
        public Uuid $member,
        public PublicId $book,
        public LibraryReadScope $scope,
        public int $section,
        public int $start,
        public int $end,
        public string $color,
        public string $note,
    ) {
    }
}
