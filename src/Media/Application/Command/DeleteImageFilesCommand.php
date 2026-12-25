<?php

declare(strict_types=1);

namespace App\Media\Application\Command;

/** Deletes stored image files whose image records are gone. */
final readonly class DeleteImageFilesCommand
{
    /** The paths one message carries at most. */
    public const int MAX_PATHS = 500;

    /** @param list<string> $paths storage paths */
    public function __construct(public array $paths)
    {
        if (count($paths) > self::MAX_PATHS) {
            throw new \InvalidArgumentException('Too many image files for one message.');
        }
    }
}
