<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;

/** An audio file that an import stored: one of a book, or that of an episode. */
interface StoredAudio
{
    public function getId(): Uuid;

    /** The book or the show that the file belongs to. */
    public function getOwnerId(): Uuid;

    /** Null when another file took it, and where this one went is not known. */
    public function getPath(): ?string;

    /** Below the library's folder; for a file without a path the last one. */
    public function getRelativePath(): string;

    public function getHash(): string;

    public function getContents(): AudioFileContents;

    /**
     * The file got another name or folder.
     *
     * @return bool whether the file changed
     */
    public function relocate(string $path, string $relativePath): bool;

    /**
     * Another file is at the path now, and nothing tells where this one went. It stays where it belongs as
     * a file that is gone, until an import finds its audio again.
     */
    public function losePath(): void;
}
