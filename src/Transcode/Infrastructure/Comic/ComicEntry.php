<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Comic;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A file in an archive. Its number is all that a program gets of it. */
#[Exclude]
final readonly class ComicEntry
{
    /** @param int|null $size in bytes; null where the archive does not say it */
    public function __construct(public int $number, public ?int $size, public string $name)
    {
    }
}
