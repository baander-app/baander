<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Intro;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use RuntimeException;
use Throwable;

#[Exclude]
final class AudioFingerprintExtractionException extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly bool $sourceFailure = false)
    {
        parent::__construct($message, $code, $previous);
    }
}
