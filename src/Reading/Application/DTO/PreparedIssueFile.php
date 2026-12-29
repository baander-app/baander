<?php

declare(strict_types=1);

namespace App\Reading\Application\DTO;

use App\Library\Application\Message\DiscoveredFile;
use App\Media\Domain\Model\Image;
use App\Shared\Domain\Model\Uuid;

/** A discovered file with everything that had to happen before the transaction that writes it. */
final readonly class PreparedIssueFile
{
    /**
     * @param Uuid|null          $copyId the copy that this file is already, at its path or before it was renamed
     * @param ReadIssueFile|null $read   null when the contents of that copy are still those of the file
     * @param Image|null         $cover  the cover of the read file, whose picture is stored and whose row is not
     */
    public function __construct(
        public DiscoveredFile $file,
        public ?Uuid $copyId,
        public ?ReadIssueFile $read,
        public ?Image $cover,
    ) {
    }
}
