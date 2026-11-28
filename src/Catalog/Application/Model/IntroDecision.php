<?php

declare(strict_types=1);

namespace App\Catalog\Application\Model;

use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;

final readonly class IntroDecision
{
    public function __construct(
        public Uuid $linkId,
        public string $fileHash,
        public string $evidenceVersion,
        public string $source,
        public string $outcome,
        public ?int $startMs = null,
        public ?int $endMs = null,
    ) {
        if ($fileHash === '' || $evidenceVersion === '' || !in_array($source, ['manual', 'chapter', 'fingerprint'], true)) {
            throw new InvalidArgumentException('Intro evidence requires a file hash, version and known source.');
        }
        if ($outcome === 'no_intro' && $startMs === null && $endMs === null) {
            return;
        }
        if ($outcome !== 'interval' || $startMs === null || $endMs === null || $startMs < 0 || $endMs <= $startMs || $endMs > 2147483647) {
            throw new InvalidArgumentException('Intro boundaries must be increasing nonnegative integer milliseconds.');
        }
    }
}
