<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use InvalidArgumentException;

/** The source file a download was created from; a source that no longer matches fails the download. */
final readonly class SourcePin
{
    /**
     * @param int $modifiedAt the file system's modification time in epoch seconds, as filemtime() reports it
     *
     * @throws InvalidArgumentException when the hash is blank or the size negative
     */
    public function __construct(
        public string $contentHash,
        public int $sizeBytes,
        public int $modifiedAt,
    ) {
        if (trim($contentHash) === '' || $sizeBytes < 0) {
            throw new InvalidArgumentException('A source pin names the content hash and the size of a file.');
        }
    }

    /** The same file as it stood when pinned: the same content, size and modification time. */
    public function matches(self $other): bool
    {
        return $this->contentHash === $other->contentHash && $this->sizeBytes === $other->sizeBytes && $this->modifiedAt === $other->modifiedAt;
    }

    /** @param array<string, mixed> $stored */
    public static function fromArray(array $stored): self
    {
        return new self((string) $stored['contentHash'], (int) $stored['sizeBytes'], (int) $stored['modifiedAt']);
    }

    /** @return array{contentHash: string, sizeBytes: int, modifiedAt: int} */
    public function toArray(): array
    {
        return ['contentHash' => $this->contentHash, 'sizeBytes' => $this->sizeBytes, 'modifiedAt' => $this->modifiedAt];
    }
}
