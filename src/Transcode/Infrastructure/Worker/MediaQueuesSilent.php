<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

/** The queues of media work got no answer for so long that media control gives up, although its lease holds. */
#[Exclude]
final class MediaQueuesSilent extends RuntimeException
{
    public const string REASON = 'media_queues_silent';

    public function __construct(float $seconds, Throwable $previous)
    {
        parent::__construct(sprintf('The queues of media work got no answer for %d seconds.', $seconds), previous: $previous);
    }
}
