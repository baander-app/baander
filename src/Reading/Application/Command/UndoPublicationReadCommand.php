<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

/** Takes a MarkPublicationReadCommand back, except where the member read on since. */
final readonly class UndoPublicationReadCommand
{
    public const int MAX_PLACES = 10_000;

    /** @param array<string, int> $places the page to open again, by the public ID of the issue */
    public function __construct(
        public Uuid $member,
        public PublicId $publication,
        public LibraryReadScope $scope,
        public DateTimeImmutable $readAt,
        public array $places,
    ) {
    }
}
