<?php

declare(strict_types=1);

namespace App\Reading\Application\DTO;

use App\Library\Application\Message\DiscoveredFile;
use App\Media\Domain\Model\Image;

/** A discovered file with everything that had to happen before the transaction that writes it. */
final readonly class PreparedIssueFile
{
    /**
     * @param list<string>       $leftPaths the paths of copies with the same contents at which these are no longer
     * @param ReadIssueFile|null $read      null when a stored copy has the contents
     * @param Image|null         $cover     the cover of the read file, whose picture is stored and whose row is not
     */
    public function __construct(
        public DiscoveredFile $file,
        public array $leftPaths,
        public ?ReadIssueFile $read = null,
        public ?Image $cover = null,
    ) {
    }
}
