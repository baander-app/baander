<?php

declare(strict_types=1);

namespace App\Transcode\Application\Exception;

use App\Transcode\Domain\ValueObject\PreparationStage;

final class TranscodeStartupUnavailableException extends \RuntimeException
{
    public function __construct(public readonly ?PreparationStage $preparationStage = null)
    {
        parent::__construct('Transcode startup is temporarily unavailable. Please retry.');
    }
}
