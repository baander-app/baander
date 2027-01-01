<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Library\Application\Message\DiscoveredFile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaContainer;

/** The files of episodes that the server fetched, each in the folder of its library. Nothing that a feed says is in a name. */
interface EpisodeFilesInterface
{
    /** @return string where the part of a file that is on its way lies */
    public function partOf(Uuid $library, PublicId $episode): string;

    public function dropPart(Uuid $library, PublicId $episode): void;

    /** Gives a complete file its place among those that are kept. */
    public function keep(Uuid $library, PublicId $episode, MediaContainer $container): DiscoveredFile;

    /** @return ?DiscoveredFile the complete file of an episode, also one that no episode has yet */
    public function find(Uuid $library, PublicId $episode): ?DiscoveredFile;

    public function isThere(string $path): bool;

    /** Removes files that no episode has any more, after the commit. */
    public function remove(Uuid $library, string ...$paths): void;

    /** @return array<string, list<string>> the files and parts that are older than a day, by the public ID of their episode */
    public function old(Uuid $library): array;

    /** @return ?int the free space of the disk in bytes; null when it cannot be read */
    public function freeBytes(Uuid $library): ?int;
}
