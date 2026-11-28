<?php

declare(strict_types=1);

namespace App\Catalog\Application\Outro;

use RuntimeException;
use Throwable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class OutroVisualExtractionException extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly bool $sourceFailure = false)
    {
        parent::__construct($message, $code, $previous);
    }
}
