<?php

declare(strict_types=1);

namespace App\Reading\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A page without text of the copy that members get for its issue, with the file as the last scan saw it. */
#[Exclude]
final readonly class PageToRecognize
{
    public function __construct(
        public Uuid $copyId,
        public Uuid $libraryId,
        public string $path,
        public string $hash,
        public int $size,
        public int $modifiedAt,
        public int $page,
    ) {
    }
}
