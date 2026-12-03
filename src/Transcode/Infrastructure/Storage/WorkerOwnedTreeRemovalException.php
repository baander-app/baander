<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Storage;

use RuntimeException;

/** A worker-owned tree whose root still exists after its removal ran. */
final class WorkerOwnedTreeRemovalException extends RuntimeException
{
    public function __construct(public readonly string $root)
    {
        parent::__construct(sprintf('The directory %s could not be removed.', $root));
    }
}
