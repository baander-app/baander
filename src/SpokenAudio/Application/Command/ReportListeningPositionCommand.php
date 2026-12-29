<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

final readonly class ReportListeningPositionCommand
{
    /** @param int $offset in milliseconds from the beginning of the file */
    public function __construct(
        public Uuid $member,
        public PublicId $book,
        public LibraryReadScope $scope,
        public PublicId $file,
        public int $offset,
        public DateTimeImmutable $observedAt,
    ) {}
}
