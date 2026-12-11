<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use InvalidArgumentException;

/**
 * Associates one title of a disc backup with the Video that plays it. The title keeps its Video
 * while the backup disappears and returns; the source revision records which confirmed title table
 * the Video's stored probe was taken from.
 */
final readonly class DiscTitleBinding
{
    public function __construct(
        public Uuid $videoId,
        public Uuid $discBackupId,
        public DiscTitle $title,
        public string $sourceRevision,
    ) {
        if (preg_match('/^[0-9a-f]{16}$/D', $sourceRevision) !== 1) {
            throw new InvalidArgumentException('A disc source revision is a 64-bit xxh3 digest.');
        }
    }

    /**
     * The `videos.hash` of a disc title. Content hashes are hexadecimal, so the colons keep this
     * identity apart from every file the library indexes.
     */
    public static function videoHash(Uuid $discBackupId, DiscTitle $title): string
    {
        return 'disc:' . $discBackupId->toString() . ':' . $title->key();
    }

    public function withRevision(string $sourceRevision): self
    {
        return new self($this->videoId, $this->discBackupId, $this->title, $sourceRevision);
    }

    /** The identity a presentation of this title is derived from; it changes with the revision. */
    public function sourceIdentity(): string
    {
        return hash('xxh128', self::videoHash($this->discBackupId, $this->title) . "\n" . $this->sourceRevision);
    }
}
