<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Names a title, or sets the direction it is read in or its language. Null leaves one as it is. */
final readonly class RenamePublicationCommand
{
    /** @param string|null $language a code of two letters, or an empty text to let the server find it */
    public function __construct(
        public PublicId $publication,
        public ?string $title,
        public ?bool $rightToLeft = null,
        public ?string $language = null,
    ) {
    }
}
