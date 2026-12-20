<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use RuntimeException;

/** Neither of two source probes named the codec of the source's first audio stream. */
final class UnidentifiedSourceCodecException extends RuntimeException
{
    public function __construct(string $firstProbe, string $secondProbe)
    {
        parent::__construct(sprintf("the source's audio codec could not be identified: the first probe %s, and the second %s", $firstProbe, $secondProbe));
    }
}
