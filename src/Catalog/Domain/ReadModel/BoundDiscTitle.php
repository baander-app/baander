<?php

declare(strict_types=1);

namespace App\Catalog\Domain\ReadModel;

use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Shared\Domain\Model\PublicId;

/** A disc title binding with the stored identity and probe of its Video. */
final readonly class BoundDiscTitle
{
    /** @param array<string, mixed> $probe */
    public function __construct(
        public DiscTitleBinding $binding,
        public PublicId $videoPublicId,
        public string $videoHash,
        public string $videoPath,
        public array $probe,
    ) {
    }
}
