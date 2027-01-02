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

    /**
     * Removes the files and parts of episodes, whether an episode has them or not. The folder of a library that is gone
     * went with it.
     *
     * @param list<string> $episodes public IDs
     */
    public function drop(Uuid $library, array $episodes): void;

    /**
     * Runs a turn in a folder that is there, unless another worker runs one, whatever the rounds say: two that write
     * one file would mix it.
     *
     * @template T
     *
     * @param callable(): T $turn
     *
     * @return ?T null when another worker is at it
     */
    public function alone(Uuid $library, callable $turn): mixed;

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
