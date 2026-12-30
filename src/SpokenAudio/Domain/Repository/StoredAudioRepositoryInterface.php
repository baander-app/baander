<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Repository;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\StoredAudio;

/** @template-covariant T of StoredAudio */
interface StoredAudioRepositoryInterface
{
    /**
     * Holds back every other writer of what the library holds until the open transaction ends, so that
     * two imports, or an import and a correction, never create one title twice.
     */
    public function lockLibrary(Uuid $libraryId): void;

    /**
     * The files at one of the paths, and those with one of the digests of a whole file or of its audio.
     *
     * @param list<string> $paths
     * @param list<string> $hashes
     * @param list<string> $audioHashes
     *
     * @return list<T>
     */
    public function findFilesLike(Uuid $libraryId, array $paths, array $hashes = [], array $audioHashes = []): array;
}
