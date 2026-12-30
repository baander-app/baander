<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Corrects fields of a podcast show for good: no import changes them afterwards. */
final readonly class CorrectShowCommand
{
    public function __construct(public PublicId $show, public ShowChange $change) {}
}
