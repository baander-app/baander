<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class ChangeMarkCommand
{
    /**
     * @param string|null $note  null leaves a stored note as it is, and an empty one removes it
     * @param string|null $color the value of a MarkColor; null leaves the color as it is
     */
    public function __construct(
        public Uuid $member,
        public PublicId $mark,
        public LibraryReadScope $scope,
        public ?string $note,
        public ?string $color,
    ) {
    }
}
