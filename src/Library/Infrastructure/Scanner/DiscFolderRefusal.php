<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Scanner;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Why a folder backup is refused, and the path that shows it. */
#[Exclude]
final readonly class DiscFolderRefusal
{
    private function __construct(
        public string $path,
        public string $reason,
    ) {
    }

    /** A member whose real path leaves the backup, or a directory that cannot be listed. */
    public static function escape(string $path): self
    {
        return new self($path, 'A disc backup member lies outside the backup.');
    }

    /** The walk stopped in the directory where the count passed the limit. */
    public static function tooManyEntries(string $directory, int $limit): self
    {
        return new self($directory, sprintf('A disc backup holds more than %d entries.', $limit));
    }
}
