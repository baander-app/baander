<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

final readonly class ReportReadingPositionCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $issue,
        public LibraryReadScope $scope,
        public int $page,
        public DateTimeImmutable $observedAt,
    ) {
    }
}
