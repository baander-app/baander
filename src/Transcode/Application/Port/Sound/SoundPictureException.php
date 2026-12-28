<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Sound;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class SoundPictureException extends RuntimeException
{
    /** @param bool $sourceFailure whether the file is at fault, so another try with the same file fails too */
    public function __construct(string $message, public readonly bool $sourceFailure)
    {
        parent::__construct($message);
    }
}
