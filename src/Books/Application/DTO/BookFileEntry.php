<?php

declare(strict_types=1);

namespace App\Books\Application\DTO;

use App\Library\Application\Message\DiscoveredFile;
use App\Media\Domain\Model\Image;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A discovered file with everything that had to happen before the transaction that files it. */
#[Exclude]
final readonly class BookFileEntry
{
    /**
     * @param list<string>  $leftPaths the paths of known files with the same contents or the same text at which these are no longer
     * @param ReadBook|null $read      null when a stored file has the contents
     * @param Image|null    $cover     the cover of the read file, whose picture is stored and whose row is not
     */
    public function __construct(
        public DiscoveredFile $file,
        public array $leftPaths,
        public ?ReadBook $read = null,
        public ?Image $cover = null,
    ) {
    }
}
