<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Shows a copy of an image file as the cover of a podcast show, for good. */
final readonly class SetShowCoverCommand
{
    public function __construct(public PublicId $show, public string $path) {}
}
