<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class SetBookmarkCommand
{
    /** In characters. */
    public const int MAX_NOTE_LENGTH = MarkText::MAX_NOTE_LENGTH;

    /** @param string|null $note null leaves a stored note as it is, and an empty one removes it */
    public function __construct(
        public Uuid $member,
        public PublicId $issue,
        public LibraryReadScope $scope,
        public int $page,
        public ?string $note,
    ) {
    }
}
