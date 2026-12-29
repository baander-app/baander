<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\SpokenAudio\Domain\Model\AudiobookFile;

/**
 * The files that one transaction looks at, as they will be stored when it ends. A file that was
 * loaded or changed before is not replaced by its stored row.
 */
final class FilesAtWork
{
    /** @var array<string, AudiobookFile> by ID */
    private array $files = [];
    /** @var array<string, true> */
    private array $added = [];
    /** @var array<string, true> */
    private array $changed = [];
    /** @var array<string, AudiobookFile> */
    private array $removed = [];

    /** @param list<AudiobookFile> $stored */
    public function load(array $stored): void
    {
        foreach ($stored as $file) {
            $id = $file->getId()->toString();
            if (!isset($this->removed[$id])) {
                $this->files[$id] ??= $file;
            }
        }
    }

    public function add(AudiobookFile $file): void
    {
        $this->files[$file->getId()->toString()] = $file;
        $this->added[$file->getId()->toString()] = true;
    }

    public function markChanged(AudiobookFile $file): void
    {
        $this->changed[$file->getId()->toString()] = true;
    }

    public function remove(AudiobookFile $file): void
    {
        $id = $file->getId()->toString();
        unset($this->files[$id]);
        $this->removed[$id] = $file;
    }

    public function isNew(AudiobookFile $file): bool
    {
        return isset($this->added[$file->getId()->toString()]);
    }

    /** Whether the file was stored otherwise when the transaction began, or not at all. */
    public function isTouched(AudiobookFile $file): bool
    {
        return $this->isNew($file) || isset($this->changed[$file->getId()->toString()]);
    }

    public function atPath(string $path): ?AudiobookFile
    {
        return array_find($this->files, static fn (AudiobookFile $file): bool => $file->getPath() === $path);
    }

    /** @return list<AudiobookFile> */
    public function all(): array
    {
        return array_values($this->files);
    }

    /** @return list<AudiobookFile> */
    public function added(): array
    {
        return array_intersect_key($this->files, $this->added) |> array_values(...);
    }

    /** @return list<AudiobookFile> without the added ones */
    public function changed(): array
    {
        return array_diff_key($this->changed, $this->added)
            |> (fn (array $changed): array => array_intersect_key($this->files, $changed))
            |> array_values(...);
    }

    /** @return list<AudiobookFile> */
    public function removed(): array
    {
        return array_values($this->removed);
    }
}
