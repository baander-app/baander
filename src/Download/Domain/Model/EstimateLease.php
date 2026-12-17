<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\Uuid;

/**
 * A work child's hold on a running estimate. Every claim raises the estimate's generation, so a
 * write that names an earlier generation is refused once another holder claimed the estimate.
 */
final readonly class EstimateLease
{
    public function __construct(
        public Uuid $estimateId,
        public int $generation,
        public string $holder,
    ) {
    }
}
