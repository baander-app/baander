<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One child of the media worker as its slot record stores it: the job kind and key it was launched
 * for, the session a video child's admission named, and the native slot and generation it holds.
 * A disc menu child that parked or waits for a grant holds no slot; a download child holds a video
 * slot under the kind `download`, which the web side's slot counts leave out.
 */
#[Exclude]
final readonly class MediaSlotHolder
{
    public function __construct(
        public string $kind,
        public string $key,
        public ?string $sessionId,
        public ?string $clientId,
        public ?int $clientGeneration,
        public DateTimeImmutable $launchedAt,
    ) {}
}
