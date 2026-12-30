<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\ValueObject\FoundAudio;

/**
 * Finds the stored file that each found one is. A file is known by its digest, then by that of its
 * audio, because a tag program that also renames changes the digest and the path at once. A stored
 * file whose audio is still at its place is another copy.
 */
final readonly class FileMatching
{
    /**
     * @param array<int, FoundAudio> $found
     * @param list<AudiobookFile>    $stored
     * @param list<string>           $leftPaths the paths of stored files at which their audio is no longer; one without a path left it before
     *
     * @return array<int, AudiobookFile> by the key of the found file
     */
    public function match(array $found, array $stored, array $leftPaths): array
    {
        uasort($found, static fn (FoundAudio $a, FoundAudio $b): int => strcmp(NameReading::sortKey($a->path), NameReading::sortKey($b->path)));
        usort($stored, static fn (AudiobookFile $a, AudiobookFile $b): int => strcmp(NameReading::sortKey($a->getRelativePath()), NameReading::sortKey($b->getRelativePath())));
        $left = array_fill_keys($leftPaths, true);
        $hasLeft = static fn (AudiobookFile $known): bool => $known->getPath() === null || isset($left[$known->getPath()]);
        $sameAudio = static fn (FoundAudio $file, AudiobookFile $known): bool => $file->audioHash !== null && $file->audioHash === $known->getContents()->audioHash;

        $matches = [];
        foreach ([
            static fn (FoundAudio $file, AudiobookFile $known): bool => $file->path === $known->getPath() && ($file->hash === $known->getHash() || $sameAudio($file, $known)),
            static fn (FoundAudio $file, AudiobookFile $known): bool => $file->hash === $known->getHash() && $hasLeft($known),
            static fn (FoundAudio $file, AudiobookFile $known): bool => $sameAudio($file, $known) && $hasLeft($known),
        ] as $isSame) {
            foreach (array_diff_key($found, $matches) as $key => $file) {
                // Files with equal contents that moved together are taken in the order of their names.
                $index = array_find_key($stored, static fn (AudiobookFile $known): bool => $isSame($file, $known));
                if ($index !== null) {
                    $matches[$key] = $stored[$index];
                    unset($stored[$index]);
                }
            }
        }

        return $matches;
    }
}
