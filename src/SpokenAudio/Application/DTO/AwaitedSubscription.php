<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;

/** A podcast of a list whose turn has come. */
final readonly class AwaitedSubscription
{
    /** @param int $tries this one included */
    public function __construct(
        public Uuid $id,
        public Uuid $library,
        public PublicId $libraryPublicId,
        public FeedAddress $address,
        public int $tries,
    ) {}
}
