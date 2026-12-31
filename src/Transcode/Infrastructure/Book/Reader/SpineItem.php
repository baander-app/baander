<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A document in the reading order of a book. */
#[Exclude]
final readonly class SpineItem
{
    /**
     * @param string                       $name    in the archive
     * @param 'document'|'drawing'|'picture' $kind
     * @param bool                         $isFixed whether the page is laid out whole, for a size of its own
     * @param 'left'|'right'|'center'|null $side
     */
    public function __construct(
        public string $name,
        public string $kind,
        public bool $isLinear,
        public bool $isFixed,
        public ?string $side,
    ) {
    }
}
