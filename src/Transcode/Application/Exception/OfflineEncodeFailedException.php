<?php

declare(strict_types=1);

namespace App\Transcode\Application\Exception;

use App\Transcode\Application\DTO\OfflineEncodeError;
use RuntimeException;
use Throwable;

final class OfflineEncodeFailedException extends RuntimeException
{
    public function __construct(
        public readonly OfflineEncodeError $error,
        string $detail,
        ?Throwable $previous = null,
    ) {
        parent::__construct($detail, previous: $previous);
    }
}
