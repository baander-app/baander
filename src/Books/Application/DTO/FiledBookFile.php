<?php

declare(strict_types=1);

namespace App\Books\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class FiledBookFile
{
    /**
     * @param bool       $keepsCover   whether a stored file uses the cover that came with this one
     * @param list<Uuid> $formerCovers images that no file uses any more
     */
    public function __construct(
        public BookFileOutcome $outcome,
        public bool $keepsCover = false,
        public array $formerCovers = [],
    ) {
    }
}
