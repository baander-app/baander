<?php

declare(strict_types=1);

namespace App\Catalog\Application\Model;

use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;

final readonly class OutroDecision
{
    public function __construct(
        public Uuid $linkId,
        public string $fileHash,
        public string $evidenceVersion,
        public string $source,
        public ?int $startMs,
        public string $evidenceHash,
        public int $generation,
    ) {
        if ($fileHash === '' || $evidenceVersion === '' || preg_match('/^[a-f0-9]{64}$/D', $evidenceHash) !== 1 || $generation < 1) {
            throw new InvalidArgumentException('Outro evidence requires a current file, generation and evidence hash.');
        }
        if (!in_array($source, ['chapter', 'fingerprint'], true) || ($startMs !== null && ($startMs < 0 || $startMs > 2147483647))) {
            throw new InvalidArgumentException('An outro point requires a known source and nonnegative integer milliseconds.');
        }
    }
}
