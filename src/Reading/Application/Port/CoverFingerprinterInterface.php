<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Domain\ValueObject\CoverFingerprint;

interface CoverFingerprinterInterface
{
    /** Null when the bytes are no picture. */
    public function of(string $jpeg): ?CoverFingerprint;
}
