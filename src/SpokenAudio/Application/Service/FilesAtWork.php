<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\SpokenAudio\Domain\Model\StoredAudio;

/**
 * The files that one transaction looks at, as they will be stored when it ends. A file that was
 * loaded or changed before is not replaced by its stored row.
 *
 * @template T of StoredAudio
 */
final class FilesAtWork
{
    /** @var array<string, T> by ID */
    private array $files = [];
    /** @var array<string, string> the book or show of each stored file when it was loaded, by the ID of the file */
    private array $formerOwners = [];
    /** @var array<string, true> */
    private array $added = [];
    /** @var array<string, true> */
    private array $changed = [];

    /** @param list<T> $stored */
    public function load(array $stored): void
    {
        foreach ($stored as $file) {
            $id = $file->getId()->toString();
            $this->files[$id] ??= $file;
            $this->formerOwners[$id] ??= $file->getOwnerId()->toString();
        }
    }

    /** @param T $file */
    public function add(StoredAudio $file): void
    {
        $this->files[$file->getId()->toString()] = $file;
        $this->added[$file->getId()->toString()] = true;
    }

    /** @param T $file */
    public function markChanged(StoredAudio $file): void
    {
        $this->changed[$file->getId()->toString()] = true;
    }

    /** @param T $file */
    public function isNew(StoredAudio $file): bool
    {
        return isset($this->added[$file->getId()->toString()]);
    }

    /**
     * Whether the file was stored otherwise when the transaction began, or not at all.
     *
     * @param T $file
     */
    public function isTouched(StoredAudio $file): bool
    {
        return $this->isNew($file) || isset($this->changed[$file->getId()->toString()]);
    }

    /** @return ?T */
    public function atPath(string $path): ?StoredAudio
    {
        return array_find($this->files, static fn (StoredAudio $file): bool => $file->getPath() === $path);
    }

    /** @return array<string, string> the book or show to which each stored file belonged before the filing, by the ID of the file */
    public function formerOwners(): array
    {
        return $this->formerOwners;
    }

    /** @return list<T> */
    public function all(): array
    {
        return array_values($this->files);
    }

    /** @return list<T> */
    public function added(): array
    {
        return array_intersect_key($this->files, $this->added) |> array_values(...);
    }

    /** @return list<T> without the added ones */
    public function changed(): array
    {
        return array_diff_key($this->changed, $this->added)
            |> (fn (array $changed): array => array_intersect_key($this->files, $changed))
            |> array_values(...);
    }
}
