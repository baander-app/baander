<?php

declare(strict_types=1);

namespace App\Download\Application\Exception;

use App\Shared\Application\Exception\ConflictException;
use Throwable;

final class DownloadPresetNameTaken extends ConflictException
{
    public const string REASON = 'name_taken';

    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The device already has a preset of that name.', ['reason' => self::REASON], $previous);
    }
}
