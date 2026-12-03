<?php

declare(strict_types=1);

namespace App\Library\Application\Message;

use App\Library\Application\DTO\DiscCandidateKind;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;

/**
 * One disc backup as the latest complete scan of its movie library observed it. The backup's
 * identity survives disappearance and return. Metadata is present only while the backup is
 * present and its title table was confirmed by content; Catalog consumes the message
 * asynchronously and reads the current observation again before acting on it.
 *
 * @phpstan-type DiscChapterMetadata array{number: int, start: float, end: float}
 * @phpstan-type DiscEntryPointMetadata array{search: float, start: float}
 * @phpstan-type BlurayEntryPointMetadata array{offset: int, start: float}
 * @phpstan-type DiscTitleMetadata array{key: string, number: int, duration: float, chapters: list<DiscChapterMetadata>, entryPoints?: list<DiscEntryPointMetadata>|list<BlurayEntryPointMetadata>, keyframeGap?: float, linear?: bool}
 * @phpstan-type DiscMetadata array{format: 'dvd'|'bluray', titles: list<DiscTitleMetadata>}
 */
final readonly class DiscBackupObserved
{
    /** @param DiscMetadata|null $metadata */
    public function __construct(
        public Uuid $backupId,
        public Uuid $libraryId,
        public string $relativePath,
        public DiscCandidateKind $kind,
        public bool $present,
        public ?array $metadata,
    ) {
        if (!$present && $metadata !== null) {
            throw new InvalidArgumentException('An absent disc backup has no confirmed metadata.');
        }
    }

    public function isConfirmed(): bool
    {
        return $this->present && $this->metadata !== null;
    }
}
