<?php

declare(strict_types=1);

namespace App\Books\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

final readonly class ReportBookPlaceCommand
{
    /**
     * @param int $character    the first one in sight
     * @param int $endSection   where the last character in sight stands, or a later section of which nothing is
     * @param int $endCharacter the one behind the last in sight
     * @param ?string $revision of the text that the places are counted in, when the client says it
     */
    public function __construct(
        public Uuid $member,
        public PublicId $book,
        public LibraryReadScope $scope,
        public int $section,
        public int $character,
        public int $endSection,
        public int $endCharacter,
        public DateTimeImmutable $observedAt,
        public ?string $revision = null,
    ) {
    }
}
